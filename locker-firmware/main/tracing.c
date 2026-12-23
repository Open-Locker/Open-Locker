#include "tracing.h"

#include "sdkconfig.h"

#if CONFIG_LC_TRACING

#include <inttypes.h>
#include <stdarg.h>
#include <stdio.h>
#include <string.h>
#include <sys/time.h>

#include "esp_app_desc.h"
#include "esp_heap_caps.h"
#include "esp_log.h"
#include "esp_random.h"
#include "esp_timer.h"
#include "freertos/FreeRTOS.h"
#include "freertos/semphr.h"
#include "freertos/task.h"
#include "lc_net_wifi/wifi.h"
#include "lc_otlp_http/otlp_http.h"
#include "lc_trace/log_record.h"
#include "lc_trace/otlp.h"
#include "lc_trace/ring.h"
#include "lc_trace/traced_ports.h"

/*
 * The owner task records spans and every task records log lines, into two
 * rings in PSRAM. The export task, below every other task of this firmware,
 * empties them over HTTPS. While it cannot send, the oldest entries are
 * overwritten. It shares no lock with the bus, so a collector that is slow or
 * gone never holds up an unlock.
 */

#define SERVICE_NAME "open-locker-firmware"
#define SPAN_BATCH 16
#define LOG_BATCH 64
/* Above the largest batch: 16 spans or 64 log lines of the greatest length. */
#define DOCUMENT_SIZE (64 * 1024)
#define EXPORT_INTERVAL_MS 5000
/* The TLS handshake runs on this stack. */
#define EXPORT_STACK_SIZE 8192
#define EXPORT_PRIORITY 2
#define SHOWN_SPANS 12
/* A log line waits no longer than this for its place in the ring. */
#define LOG_LOCK_MS 10

static const char *TAG = "tracing";

/* One kind of record on its way out: its ring, and the batch that is being sent. */
typedef struct {
    const char *path;
    lc_ring_t ring;
    void *batch;
    size_t batch_max;
    size_t batched;
    /* In a row, for the pause before the next try. */
    unsigned failures;
    int64_t next_try_us;
    uint32_t sent;
    uint32_t refused;
    char url[LC_TRACE_ENDPOINT_MAX + 16];
    size_t (*encode)(const lc_otlp_resource_t *resource, const void *batch, size_t count, char *out,
                     size_t capacity);
} signal_t;

static bool recording;
static bool exporting;
static lc_traced_t traced;
static SemaphoreHandle_t span_lock;
static SemaphoreHandle_t log_lock;
static StaticSemaphore_t span_lock_buffer;
static StaticSemaphore_t log_lock_buffer;
static TaskHandle_t owner_handle;
static TaskHandle_t export_handle;
static vprintf_like_t console_vprintf;
static char *document;
static int last_status;
static char header[LC_TRACE_HEADER_MAX + 1];
static char instance_id[LC_UUID_SIZE];

static size_t encode_spans(const lc_otlp_resource_t *resource, const void *batch, size_t count,
                           char *out, size_t capacity)
{
    return lc_otlp_encode_spans(resource, batch, count, out, capacity);
}

static size_t encode_logs(const lc_otlp_resource_t *resource, const void *batch, size_t count,
                          char *out, size_t capacity)
{
    return lc_otlp_encode_logs(resource, batch, count, out, capacity);
}

static signal_t spans = {.path = "/v1/traces", .batch_max = SPAN_BATCH, .encode = encode_spans};
static signal_t logs = {.path = "/v1/logs", .batch_max = LOG_BATCH, .encode = encode_logs};

/* ---- What the tracer needs ---- */

static int64_t now_us(void *ctx)
{
    (void)ctx;
    return esp_timer_get_time();
}

static void fill_random(void *ctx, void *out, size_t length)
{
    (void)ctx;
    esp_fill_random(out, length);
}

static void lock_spans(void *ctx)
{
    (void)ctx;
    xSemaphoreTake(span_lock, portMAX_DELAY);
}

static void unlock_spans(void *ctx)
{
    (void)ctx;
    xSemaphoreGive(span_lock);
}

static bool on_owner_task(void)
{
    return recording && owner_handle != NULL && xTaskGetCurrentTaskHandle() == owner_handle;
}

/* ---- Log lines ---- */

/* Behind every ESP_LOGx: the console gets the line as before, the ring a copy. */
static int record_log(const char *format, va_list arguments)
{
    static char line[LC_LOG_BODY_MAX + 40];
    static lc_log_record_t record;
    va_list copy;

    va_copy(copy, arguments);
    int written = console_vprintf(format, arguments);

    /* What the export itself logs would keep it busy for good. */
    if (xTaskGetCurrentTaskHandle() != export_handle &&
        xSemaphoreTake(log_lock, pdMS_TO_TICKS(LOG_LOCK_MS)) == pdTRUE) {
        vsnprintf(line, sizeof(line), format, copy);
        if (lc_log_parse(line, &record)) {
            const lc_span_t *span = on_owner_task() ? lc_tracer_current(&traced.tracer) : NULL;
            record.time_us = esp_timer_get_time();
            record.has_context = span != NULL;
            if (span != NULL) {
                record.context = span->context;
            }
            lc_ring_push(&logs.ring, &record);
        }
        xSemaphoreGive(log_lock);
    }
    va_end(copy);
    return written;
}

/* ---- Export ---- */

static size_t take(signal_t *signal, SemaphoreHandle_t lock)
{
    xSemaphoreTake(lock, portMAX_DELAY);
    size_t taken = lc_ring_take(&signal->ring, signal->batch, signal->batch_max);
    xSemaphoreGive(lock);
    return taken;
}

/* Sends until the ring is empty. False when the collector did not take a batch. */
static bool send_all(signal_t *signal, SemaphoreHandle_t lock)
{
    struct timeval wall;

    for (;;) {
        if (signal->batched == 0) {
            signal->batched = take(signal, lock);
        }
        if (signal->batched == 0) {
            return true;
        }

        gettimeofday(&wall, NULL);
        const lc_otlp_resource_t resource = {
            .service_name = SERVICE_NAME,
            .service_version = esp_app_get_description()->version,
            .instance_id = instance_id,
            .unix_offset_us = (int64_t)wall.tv_sec * 1000000 + wall.tv_usec - esp_timer_get_time(),
        };
        size_t length =
            signal->encode(&resource, signal->batch, signal->batched, document, DOCUMENT_SIZE);
        lc_otlp_outcome_t outcome = LC_OTLP_REFUSED;
        if (length > 0) {
            last_status = lc_otlp_http_post(&(lc_otlp_post_t){
                .url = signal->url, .header = header, .body = document, .length = length});
            outcome = lc_otlp_outcome(last_status);
        }
        if (outcome == LC_OTLP_RETRY) {
            return false;
        }
        const bool delivered = outcome == LC_OTLP_DELIVERED;
        *(delivered ? &signal->sent : &signal->refused) += signal->batched;
        signal->batched = 0;
        if (!delivered) {
            return false;
        }
    }
}

/* Each signal has its own pause, so one that is not taken does not hold up the other. */
static void export_signal(signal_t *signal, SemaphoreHandle_t lock)
{
    if (esp_timer_get_time() < signal->next_try_us) {
        return;
    }
    if (send_all(signal, lock)) {
        signal->failures = 0;
        return;
    }
    ++signal->failures;
    signal->next_try_us =
        esp_timer_get_time() + (int64_t)lc_otlp_backoff_ms(signal->failures) * 1000;
    ESP_LOGW(TAG, "the collector did not take %s (HTTP status %d)", signal->path,
             last_status);
}

static void export_task(void *arg)
{
    (void)arg;

    for (;;) {
        vTaskDelay(pdMS_TO_TICKS(EXPORT_INTERVAL_MS));
        /* Without the time neither the certificate nor a time stamp is right. */
        if (!lc_wifi_time_valid()) {
            continue;
        }
        export_signal(&spans, span_lock);
        export_signal(&logs, log_lock);
        lc_otlp_http_close();
    }
}

/* ---- Start ---- */

static void *allocate(size_t size)
{
    return heap_caps_calloc(1, size, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
}

static bool allocate_signal(signal_t *signal, size_t record_size, size_t capacity)
{
    void *memory = allocate(record_size * capacity);
    signal->batch = allocate(record_size * signal->batch_max);
    if (memory == NULL || signal->batch == NULL) {
        return false;
    }
    lc_ring_init(&signal->ring, memory, record_size, capacity);
    return true;
}

/* On the bench there is no topic; the span names then say so. */
static void set_topic(char out[LC_TRACED_TOPIC_MAX + 1], lc_topic_t topic, const char *bench_name)
{
    if (instance_id[0] == '\0' ||
        !lc_mqtt_topic(topic, instance_id, out, LC_TRACED_TOPIC_MAX + 1)) {
        snprintf(out, LC_TRACED_TOPIC_MAX + 1, "%s", bench_name);
    }
}

void tracing_start(const tracing_config_t *config)
{
    const bool has_endpoint = config->settings.endpoint[0] != '\0';
    if (config->configured && !has_endpoint) {
        return;
    }

    lc_tracer_memory_t *memory = allocate(sizeof(*memory));
    document = allocate(DOCUMENT_SIZE);
    if (memory == NULL || document == NULL ||
        !allocate_signal(&spans, sizeof(lc_span_t), CONFIG_LC_TRACING_SPANS) ||
        !allocate_signal(&logs, sizeof(lc_log_record_t), CONFIG_LC_TRACING_LOGS)) {
        /* Nothing is given back: this happens once, on a board whose PSRAM failed. */
        ESP_LOGW(TAG, "no PSRAM for traces: tracing is off");
        return;
    }
    span_lock = xSemaphoreCreateMutexStatic(&span_lock_buffer);
    log_lock = xSemaphoreCreateMutexStatic(&log_lock_buffer);

    snprintf(instance_id, sizeof(instance_id), "%s", config->locker_uuid);
    snprintf(header, sizeof(header), "%s", config->settings.header);
    lc_tracer_init(&traced.tracer, memory, &spans.ring,
                   &(lc_tracer_source_t){.now_us = now_us,
                                         .random = fill_random,
                                         .lock = lock_spans,
                                         .unlock = unlock_spans});
    set_topic(traced.command_topic, LC_TOPIC_COMMAND, "console/command");
    set_topic(traced.response_topic, LC_TOPIC_RESPONSE, "console/response");
    set_topic(traced.event_topic, LC_TOPIC_EVENT, "console/event");
    snprintf(traced.locker_uuid, sizeof(traced.locker_uuid), "%s", instance_id);
    traced.error_code = lc_mqtt_error_code;
    recording = true;

    if (config->configured &&
        lc_otlp_url(config->settings.endpoint, spans.path, spans.url, sizeof(spans.url)) &&
        lc_otlp_url(config->settings.endpoint, logs.path, logs.url, sizeof(logs.url))) {
        exporting = xTaskCreate(export_task, "tracing", EXPORT_STACK_SIZE, NULL, EXPORT_PRIORITY,
                                &export_handle) == pdPASS;
    }
    console_vprintf = esp_log_set_vprintf(record_log);
    ESP_LOGI(TAG, "recording traces and logs%s", exporting ? "" : ", not sending them");
}

/* ---- Ports ---- */

lc_command_journal_port_t tracing_journal(const lc_command_journal_port_t *journal)
{
    return recording ? lc_traced_journal(&traced, journal) : *journal;
}

lc_locker_bus_port_t tracing_bus(const lc_locker_bus_port_t *bus)
{
    return recording ? lc_traced_bus(&traced, bus) : *bus;
}

lc_outbound_port_t tracing_outbound(const lc_outbound_port_t *outbound)
{
    return recording ? lc_traced_outbound(&traced, outbound) : *outbound;
}

/* ---- Owner task ---- */

void tracing_set_owner(void)
{
    owner_handle = xTaskGetCurrentTaskHandle();
}

void tracing_command_begin(const lc_command_t *command)
{
    if (recording) {
        lc_traced_command_begin(&traced, command);
    }
}

void tracing_command_end(void)
{
    if (recording) {
        lc_traced_command_end(&traced);
    }
}

void tracing_publish_result(uint32_t publish_id, bool acknowledged)
{
    if (recording) {
        lc_tracer_publish_result(&traced.tracer, publish_id, acknowledged);
    }
}

void tracing_stamp(lc_mqtt_envelope_t *envelope)
{
    lc_span_t *span = recording ? lc_tracer_current(&traced.tracer) : NULL;
    if (span != NULL) {
        lc_traceparent_format(&span->context, envelope->traceparent);
        lc_span_text(span, LC_ATTR_MESSAGE_ID, envelope->message_id);
    }
}

/* ---- Any task ---- */

void tracing_bus_waited(int64_t wait_us)
{
    if (on_owner_task()) {
        lc_span_number(lc_tracer_current(&traced.tracer), LC_ATTR_BUS_WAIT_US, wait_us);
    }
}

static void show_span(const lc_span_t *span, void (*write)(void *ctx, const char *text), void *ctx)
{
    char text[256];
    char trace_id[2 * LC_TRACE_ID_BYTES + 1];
    char span_id[2 * LC_SPAN_ID_BYTES + 1];
    char parent_id[2 * LC_SPAN_ID_BYTES + 1] = "-";

    lc_trace_hex(span->context.trace_id, LC_TRACE_ID_BYTES, trace_id);
    lc_trace_hex(span->context.span_id, LC_SPAN_ID_BYTES, span_id);
    if (span->has_parent) {
        lc_trace_hex(span->parent_id, LC_SPAN_ID_BYTES, parent_id);
    }
    snprintf(text, sizeof(text),
             "span trace=%s id=%s parent=%s start_us=%" PRId64 " took_us=%" PRId64 " %s %s\n",
             trace_id, span_id, parent_id, span->start_us, span->end_us - span->start_us,
             span->failed ? "FAILED" : "ok", span->name);
    write(ctx, text);
}

void tracing_show(void (*write)(void *ctx, const char *text), void *ctx)
{
    static lc_span_t *shown;
    char text[192];

    if (!recording) {
        write(ctx, "ok trace=off\n");
        return;
    }
    if (shown == NULL) {
        shown = allocate(SHOWN_SPANS * sizeof(*shown));
    }
    if (shown != NULL) {
        xSemaphoreTake(span_lock, portMAX_DELAY);
        size_t count = lc_ring_newest(&spans.ring, shown, SHOWN_SPANS);
        xSemaphoreGive(span_lock);
        for (size_t i = 0; i < count; ++i) {
            show_span(&shown[i], write, ctx);
        }
    }
    /* Read without the locks: each is one number, for a person to look at. */
    snprintf(text, sizeof(text),
             "ok trace=%s spans=%u spans_sent=%" PRIu32 " spans_lost=%" PRIu32
             " logs=%u logs_sent=%" PRIu32 " logs_lost=%" PRIu32 " last_status=%d\n",
             exporting ? "sending" : "recording", (unsigned)(spans.ring.count + spans.batched),
             spans.sent, spans.ring.dropped + spans.refused,
             (unsigned)(logs.ring.count + logs.batched), logs.sent,
             logs.ring.dropped + logs.refused, last_status);
    write(ctx, text);
}

#else

void tracing_start(const tracing_config_t *config)
{
    (void)config;
}

lc_command_journal_port_t tracing_journal(const lc_command_journal_port_t *journal)
{
    return *journal;
}

lc_locker_bus_port_t tracing_bus(const lc_locker_bus_port_t *bus)
{
    return *bus;
}

lc_outbound_port_t tracing_outbound(const lc_outbound_port_t *outbound)
{
    return *outbound;
}

void tracing_set_owner(void)
{
}

void tracing_command_begin(const lc_command_t *command)
{
    (void)command;
}

void tracing_command_end(void)
{
}

void tracing_publish_result(uint32_t publish_id, bool acknowledged)
{
    (void)publish_id;
    (void)acknowledged;
}

void tracing_stamp(lc_mqtt_envelope_t *envelope)
{
    (void)envelope;
}

void tracing_bus_waited(int64_t wait_us)
{
    (void)wait_us;
}

void tracing_show(void (*write)(void *ctx, const char *text), void *ctx)
{
    write(ctx, "ok trace=off\n");
}

#endif
