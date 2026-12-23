#include <string.h>

#include "esp_log.h"
#include "esp_task_wdt.h"
#include "esp_timer.h"
#include "freertos/FreeRTOS.h"
#include "freertos/task.h"
#include "lc_net_wifi/wifi.h"
#include "runtime.h"
#include "tracing.h"

/*
 * The owner task: the one place the use cases run. Driving adapters (the MQTT
 * transport, the console, the Wi-Fi events) post to its inputs (owner_queue.h);
 * this task takes them one at a time, so no two commands, and no configuration
 * and unlock, can ever interleave. A slow bus exchange blocks it for over a
 * second while events keep arriving; they wait in their own queues, so a burst
 * of acknowledgements cannot push a command out.
 */

#define TICK_MS 100
/* How long the network may be up without a valid time before it is reported. */
#define TIME_WARNING_MS 30000
/* The application keeps a few kilobytes of working copies on this stack. */
#define STACK_SIZE 12288
#define PRIORITY 6

/*
 * The owner task is on the task watchdog, so a hang restarts the unit instead of
 * leaving everything that waits for it waiting. It checks in before a step and
 * again before the tick, so each has its own budget. The longest of them is one
 * bus exchange after waiting for a console one, each up to a settle period plus
 * a reply deadline.
 */
_Static_assert(CONFIG_ESP_TASK_WDT_TIMEOUT_S * 1000 >=
                   2 * (CONFIG_LC_RS485_SETTLE_PERIOD_MS + CONFIG_LC_RS485_REPLY_DEADLINE_MS) + 2000,
               "raise CONFIG_ESP_TASK_WDT_TIMEOUT_S above two bus exchanges");

static const char *TAG = "owner";

device_state_t device_state;

static TaskHandle_t task;
static owner_context_t owner;
static bool network_up;
static int64_t network_up_ms;
static bool time_warned;
static bool session_started;
static int command_subscription = -1;

static void dispatch(lc_event_kind_t kind)
{
    lc_event_t event;

    memset(&event, 0, sizeof(event));
    event.kind = kind;
    lc_app_dispatch(owner.app, &event);
}

static void refresh_device_state(void)
{
    lc_network_settings_t settings;
    const lc_identity_t *identity = lc_provision_identity(owner.provision);

    device_state.enrolled = identity->enrolled;
    device_state.pending = identity->enrollment_pending;
    device_state.configured = owner.settings_store.load(owner.settings_store.ctx, &settings);
}

/* ---- Connecting ---- */

/* Starts the MQTT session once the network, the clock and an identity to use are all there. */
static void maybe_start_session(void)
{
    if (session_started || owner.bench_mode || !network_up) {
        return;
    }
    if (!lc_wifi_time_valid()) {
        /* The certificate check needs the date; a network that blocks NTP waits here for good. */
        if (!time_warned && esp_timer_get_time() / 1000 - network_up_ms >= TIME_WARNING_MS) {
            ESP_LOGW(TAG, "the network is up but the time is not set (NTP blocked?); not connecting");
            time_warned = true;
        }
        return;
    }

    /* Nothing to enroll with, or an enrollment that needs a reset: no reason to connect. */
    if (!lc_provision_wants_session(owner.provision)) {
        return;
    }
    const lc_identity_t *identity = lc_provision_identity(owner.provision);

    lc_network_settings_t settings;
    if (!owner.settings_store.load(owner.settings_store.ctx, &settings)) {
        return;
    }

    mqtt_session_config_t config;
    memset(&config, 0, sizeof(config));
    memcpy(config.broker_uri, settings.broker_url, sizeof(config.broker_uri));
    memcpy(config.client_id, identity->client_id, sizeof(config.client_id));
    if (identity->enrolled) {
        memcpy(config.username, identity->mqtt_user, sizeof(config.username));
        memcpy(config.password, identity->mqtt_password, sizeof(config.password));
        memcpy(config.locker_uuid, identity->locker_uuid, sizeof(config.locker_uuid));
    } else {
        memcpy(config.username, identity->bootstrap_user, sizeof(config.username));
        memcpy(config.password, identity->bootstrap_password, sizeof(config.password));
    }

    session_started = mqtt_session_start(&config);
    if (!session_started) {
        ESP_LOGE(TAG, "the MQTT session could not be started");
    }
    memset(&config, 0, sizeof(config));
    memset(&settings, 0, sizeof(settings));
}

static void on_transport_connected(void)
{
    if (lc_provision_identity(owner.provision)->enrolled) {
        command_subscription = mqtt_session_subscribe_commands();
        if (command_subscription < 0) {
            ESP_LOGE(TAG, "the command subscription could not be requested");
        }
    } else {
        lc_provision_on_connected(owner.provision);
    }
}

static void on_subscribed(int message_id)
{
    if (lc_provision_identity(owner.provision)->enrolled) {
        /* Commands are taken only from here on (S3-H11). */
        if (message_id == command_subscription) {
            dispatch(LC_EVENT_CONNECTED);
            lc_commission_set_online(owner.commission, true);
        }
    } else if (message_id == mqtt_session_reply_subscription()) {
        lc_provision_on_subscribed(owner.provision);
    }
}

static void on_provision_reply(const lc_provisioning_reply_t *reply)
{
    lc_provision_on_reply(owner.provision, reply);

    switch (lc_provision_state(owner.provision)) {
    case LC_PROVISION_ENROLLED:
        ESP_LOGI(TAG, "enrolled; restarting to connect with the issued identity");
        refresh_device_state();
        owner.system.restart(owner.system.ctx);
        break;
    case LC_PROVISION_REJECTED:
        ESP_LOGW(TAG, "the backend refused the provisioning token");
        refresh_device_state();
        break;
    case LC_PROVISION_STORE_FAILED:
        ESP_LOGE(TAG, "the issued identity could not be stored; reset the device");
        break;
    case LC_PROVISION_IDLE:
    case LC_PROVISION_WAITING_FOR_SUBSCRIPTION:
    case LC_PROVISION_WAITING_FOR_REPLY:
    case LC_PROVISION_OUTCOME_UNKNOWN:
    default:
        break;
    }
}

/* ---- The loop ---- */

static void on_control(const owner_control_t *event)
{
    switch (event->kind) {
    case OWNER_APP: {
        lc_event_t app_event;

        /* The command stays empty: commands do not come through here. */
        memset(&app_event, 0, sizeof(app_event));
        app_event.kind = event->app_kind;
        switch (event->app_kind) {
        case LC_EVENT_PUBLISH_ACKNOWLEDGED:
        case LC_EVENT_PUBLISH_FAILED:
            app_event.publish_id = (lc_publish_id_t)event->value;
            tracing_publish_result(event->value, event->app_kind == LC_EVENT_PUBLISH_ACKNOWLEDGED);
            break;
        case LC_EVENT_COMMAND:
        case LC_EVENT_CONNECTED:
        case LC_EVENT_DISCONNECTED:
        case LC_EVENT_TICK:
        default:
            break;
        }
        lc_app_dispatch(owner.app, &app_event);
        break;
    }
    case OWNER_NETWORK_UP:
        network_up = true;
        network_up_ms = esp_timer_get_time() / 1000;
        time_warned = false;
        break;
    case OWNER_NETWORK_DOWN:
        network_up = false;
        break;
    case OWNER_TRANSPORT_CONNECTED:
        on_transport_connected();
        break;
    case OWNER_TRANSPORT_DISCONNECTED:
        if (lc_provision_identity(owner.provision)->enrolled) {
            dispatch(LC_EVENT_DISCONNECTED);
            lc_commission_set_online(owner.commission, false);
        }
        break;
    case OWNER_SUBSCRIBED:
        on_subscribed((int)event->value);
        break;
    case OWNER_RESET:
        switch (lc_commission_reset(owner.commission)) {
        case LC_RESET_DONE:
            break;
        case LC_RESET_FAILED:
            ESP_LOGE(TAG, "the reset could not be stored and was not done");
            break;
        case LC_RESET_PARTIAL:
            ESP_LOGE(TAG, "the reset is partial: mapping or settings were not cleared");
            break;
        }
        break;
    }
}

static void on_command(const lc_command_t *command)
{
    /* The slot is the command's only copy; handle_command reads it in place. */
    tracing_command_begin(command);
    lc_app_handle_command(owner.app, command);
    tracing_command_end();
}

static void on_setup(const owner_setup_t *setup)
{
    (void)lc_commission_apply_from(owner.commission, setup->channel, &setup->request);
    refresh_device_state();
}

static const owner_handlers_t handlers = {
    .control = on_control,
    .command = on_command,
    .setup = on_setup,
    .reply = on_provision_reply,
};

static void owner_task(void *arg)
{
    (void)arg;
    int64_t last_tick_ms = esp_timer_get_time() / 1000;

    tracing_set_owner();
    if (esp_task_wdt_add(NULL) != ESP_OK) {
        ESP_LOGE(TAG, "the owner task could not be put on the task watchdog");
    }
    for (;;) {
        (void)esp_task_wdt_reset();
        /* Idle means nothing at all was handled. */
        bool idle = !owner_queue_step(&handlers, TICK_MS);

        int64_t now_ms = esp_timer_get_time() / 1000;
        if (now_ms - last_tick_ms >= TICK_MS) {
            last_tick_ms = now_ms;
            /* The tick's door poll gets its own budget: the step above may have used two exchanges. */
            (void)esp_task_wdt_reset();
            /* One sector erase (up to about 500 ms) or one compaction per idle tick. */
            if (idle) {
                (void)lc_journal_maintain(owner.journal);
            }
            lc_provision_tick(owner.provision);
            dispatch(LC_EVENT_TICK);
            maybe_start_session();
        }
    }
}

bool owner_start(const owner_context_t *context)
{
    owner = *context;
    if (!owner_queue_init()) {
        return false;
    }
    refresh_device_state();
    return xTaskCreate(owner_task, "owner", STACK_SIZE, NULL, PRIORITY, &task) == pdPASS;
}

bool owner_stack_free(uint32_t *bytes)
{
    if (task == NULL) {
        return false;
    }
    /* ESP-IDF counts stack in bytes, not words. */
    *bytes = (uint32_t)uxTaskGetStackHighWaterMark(task);
    return true;
}
