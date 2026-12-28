#include <stdio.h>
#include <string.h>

#include "fakes/fake_ports.h"
#include "lc_application/commission_device.h"
#include "unity.h"

#define LOCKER_UUID "11111111-1111-1111-1111-111111111111"

static fake_settings_store_t settings;
static fake_identity_store_t identity;
static fake_config_store_t config;
static fake_trace_store_t trace;
static fake_outbound_t outbound;
static fake_system_t device;
static lc_commission_t commission;
static unsigned stop_count;
static unsigned reply_count;
static lc_commission_result_t last_reply;
static lc_commission_channel_t last_channel;

static void stop_commands(void *ctx)
{
    (void)ctx;
    fake_trace("commission.stop_commands");
    ++stop_count;
}

static void reply(void *ctx, lc_commission_channel_t channel, lc_commission_result_t result)
{
    (void)ctx;
    fake_trace("commission.reply");
    ++reply_count;
    last_reply = result;
    last_channel = channel;
}

void setUp(void)
{
    fake_trace_reset();
    fake_settings_store_init(&settings);
    fake_identity_store_init(&identity);
    fake_config_store_init(&config);
    fake_trace_store_init(&trace);
    fake_outbound_init(&outbound);
    memset(&device, 0, sizeof(device));
    stop_count = 0;
    reply_count = 0;

    identity.has = true;
    snprintf(identity.identity.client_id, sizeof(identity.identity.client_id), "client-abc");

    const lc_commission_ports_t ports = {
        .settings_store = fake_settings_store_port(&settings),
        .identity_store = fake_identity_store_port(&identity),
        .config_store = fake_config_store_port(&config),
        .trace_store = fake_trace_store_port(&trace),
        .outbound = fake_outbound_port(&outbound),
        .system = fake_system_port(&device),
        .stop_commands = stop_commands,
        .reply = reply,
    };
    lc_commission_init(&commission, &ports);
}

void tearDown(void)
{
}

static lc_setup_request_t request(void)
{
    lc_setup_request_t setup;
    memset(&setup, 0, sizeof(setup));
    snprintf(setup.ssid, sizeof(setup.ssid), "workshop");
    snprintf(setup.wifi_password, sizeof(setup.wifi_password), "correct horse");
    snprintf(setup.broker_url, sizeof(setup.broker_url), "mqtts://broker.example:8883");
    snprintf(setup.bootstrap_user, sizeof(setup.bootstrap_user), "bootstrap");
    snprintf(setup.bootstrap_password, sizeof(setup.bootstrap_password), "bootstrap-secret");
    snprintf(setup.token, sizeof(setup.token), "one-time-token");
    return setup;
}

/* A device that has been enrolled and configured, and is online. */
static void enroll(void)
{
    identity.identity.enrolled = true;
    snprintf(identity.identity.mqtt_user, sizeof(identity.identity.mqtt_user), "issued-user");
    snprintf(identity.identity.mqtt_password, sizeof(identity.identity.mqtt_password),
             "issued-password");
    snprintf(identity.identity.locker_uuid, sizeof(identity.identity.locker_uuid), LOCKER_UUID);
    config.has = true;
    config.config.applied = true;
    config.config.count = 2;
    settings.has = true;
    settings.settings.configured = true;
    snprintf(settings.settings.ssid, sizeof(settings.settings.ssid), "old-network");
    snprintf(settings.settings.broker_url, sizeof(settings.settings.broker_url),
             "mqtts://enrolled-with.example");
}

static void assert_nothing_stored(void)
{
    TEST_ASSERT_EQUAL_UINT(0, settings.save_count);
    TEST_ASSERT_EQUAL_UINT(0, identity.save_count);
    TEST_ASSERT_EQUAL_UINT(0, config.save_count);
    TEST_ASSERT_EQUAL_UINT(0, config.clear_count);
    TEST_ASSERT_EQUAL_UINT(0, settings.clear_count);
    TEST_ASSERT_EQUAL_UINT(0, device.restart_count);
}

void test_S5_H01_valid_settings_are_saved_then_acknowledged_then_the_restart_is_requested(void)
{
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_TRUE(settings.settings.configured);
    TEST_ASSERT_EQUAL_STRING("workshop", settings.settings.ssid);
    TEST_ASSERT_EQUAL_STRING("correct horse", settings.settings.wifi_password);
    TEST_ASSERT_EQUAL_STRING("mqtts://broker.example:8883", settings.settings.broker_url);
    TEST_ASSERT_EQUAL_STRING("bootstrap", identity.identity.bootstrap_user);
    TEST_ASSERT_EQUAL_STRING("bootstrap-secret", identity.identity.bootstrap_password);
    TEST_ASSERT_EQUAL_STRING("one-time-token", identity.identity.token);
    TEST_ASSERT_EQUAL_STRING("client-abc", identity.identity.client_id);
    TEST_ASSERT_FALSE(identity.identity.enrolled);

    TEST_ASSERT_EQUAL_UINT(1, reply_count);
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, last_reply);
    TEST_ASSERT_EQUAL_UINT(1, device.restart_count);
    TEST_ASSERT_TRUE(fake_trace_first("settings.save") >= 0);
    TEST_ASSERT_TRUE(fake_trace_first("identity.save") >= 0);
    TEST_ASSERT_TRUE(fake_trace_first("settings.save") < fake_trace_first("commission.reply"));
    TEST_ASSERT_TRUE(fake_trace_first("identity.save") < fake_trace_first("commission.reply"));
    TEST_ASSERT_TRUE(fake_trace_first("commission.reply") < fake_trace_first("system.restart"));
}

void test_S5_H02_invalid_settings_are_rejected_and_nothing_is_saved(void)
{
    lc_setup_request_t cases[9];
    for (size_t i = 0; i < sizeof(cases) / sizeof(cases[0]); ++i) {
        cases[i] = request();
    }
    cases[0].ssid[0] = '\0';
    snprintf(cases[1].wifi_password, sizeof(cases[1].wifi_password), "short");
    snprintf(cases[2].broker_url, sizeof(cases[2].broker_url), "mqtt://broker.example:1883");
    snprintf(cases[3].broker_url, sizeof(cases[3].broker_url), "https://broker.example");
    cases[4].broker_url[0] = '\0';
    snprintf(cases[5].broker_url, sizeof(cases[5].broker_url), "mqtts://");
    /* A device that is not enrolled needs all three enrollment values. */
    cases[6].token[0] = '\0';
    cases[7].bootstrap_user[0] = '\0';
    /* A text that fills its field leaves no room for the terminator. */
    memset(cases[8].ssid, 'a', sizeof(cases[8].ssid));

    for (size_t i = 0; i < sizeof(cases) / sizeof(cases[0]); ++i) {
        TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, lc_commission_apply(&commission, &cases[i]));
        TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, last_reply);
        TEST_ASSERT_EQUAL_UINT(i + 1, reply_count);
    }

    assert_nothing_stored();
    TEST_ASSERT_EQUAL_UINT(0, stop_count);

    /* An open network is a valid choice. */
    lc_setup_request_t open_network = request();
    open_network.wifi_password[0] = '\0';
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &open_network));
}

/* Wi-Fi allows a 32-byte SSID and a 64-character password: both fit and are saved. */
void test_the_longest_ssid_and_wifi_password_are_saved(void)
{
    lc_setup_request_t longest = request();
    memset(longest.ssid, 's', LC_SSID_MAX);
    longest.ssid[LC_SSID_MAX] = '\0';
    memset(longest.wifi_password, 'p', LC_WIFI_PASSWORD_MAX);
    longest.wifi_password[LC_WIFI_PASSWORD_MAX] = '\0';

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &longest));
    TEST_ASSERT_EQUAL_UINT(LC_SSID_MAX, strlen(settings.settings.ssid));
    TEST_ASSERT_EQUAL_UINT(LC_WIFI_PASSWORD_MAX, strlen(settings.settings.wifi_password));
}

void test_S5_H19_a_development_build_also_accepts_a_plain_mqtt_broker(void)
{
    lc_commission_allow_plaintext(&commission, true);

    lc_setup_request_t empty_host = request();
    snprintf(empty_host.broker_url, sizeof(empty_host.broker_url), "mqtt://");
    lc_setup_request_t other_scheme = request();
    snprintf(other_scheme.broker_url, sizeof(other_scheme.broker_url), "tcp://broker.example");
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, lc_commission_apply(&commission, &empty_host));
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, lc_commission_apply(&commission, &other_scheme));
    assert_nothing_stored();

    lc_setup_request_t plain = request();
    snprintf(plain.broker_url, sizeof(plain.broker_url), "mqtt://broker.example:1883");
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &plain));
    TEST_ASSERT_EQUAL_STRING("mqtt://broker.example:1883", settings.settings.broker_url);
}

void test_S5_H03_store_failure_produces_no_acknowledgement_and_no_restart(void)
{
    const lc_setup_request_t setup = request();

    settings.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, last_reply);
    TEST_ASSERT_EQUAL_UINT(0, device.restart_count);

    settings.save_ok = true;
    identity.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, last_reply);
    TEST_ASSERT_EQUAL_UINT(0, device.restart_count);
    TEST_ASSERT_FALSE(identity.identity.token[0] != '\0');
}

void test_failed_identity_save_leaves_the_old_network_and_the_old_bootstrap(void)
{
    /* A device commissioned before, not yet enrolled, being set up again. */
    settings.has = true;
    settings.settings.configured = true;
    snprintf(settings.settings.ssid, sizeof(settings.settings.ssid), "old-network");
    snprintf(identity.identity.bootstrap_user, sizeof(identity.identity.bootstrap_user), "old-user");
    snprintf(identity.identity.token, sizeof(identity.identity.token), "old-token");
    identity.save_ok = false;
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));

    /* Reloaded as the next start would: old or new, never a mix. */
    lc_network_settings_t reloaded_settings;
    lc_identity_t reloaded_identity;
    TEST_ASSERT_TRUE(settings.has);
    reloaded_settings = settings.settings;
    reloaded_identity = identity.identity;
    TEST_ASSERT_EQUAL_STRING("old-network", reloaded_settings.ssid);
    TEST_ASSERT_EQUAL_STRING("old-user", reloaded_identity.bootstrap_user);
    TEST_ASSERT_EQUAL_STRING("old-token", reloaded_identity.token);
    TEST_ASSERT_EQUAL_UINT(0, device.restart_count);
}

void test_failed_identity_save_on_a_blank_device_leaves_it_unconfigured(void)
{
    identity.save_ok = false;
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_FALSE(settings.has);
}

/* An identity that is there but unreadable may be an enrollment: nothing may overwrite it. */
void test_S5_H20_an_unreadable_identity_refuses_settings_and_stores_nothing(void)
{
    identity.has = true;
    identity.identity.enrolled = true;
    identity.unreadable = true;
    lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));
    assert_nothing_stored();
    TEST_ASSERT_TRUE(identity.identity.enrolled);
}

void test_a_device_with_no_stored_identity_is_set_up_as_not_enrolled(void)
{
    identity.has = false;
    lc_setup_request_t setup = request();

    /* Not enrolled, so the enrollment values are needed. */
    setup.token[0] = '\0';
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, lc_commission_apply(&commission, &setup));
    assert_nothing_stored();

    setup = request();
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_FALSE(identity.identity.enrolled);
    TEST_ASSERT_FALSE(identity.identity.enrollment_pending);
    TEST_ASSERT_EQUAL_STRING("one-time-token", identity.identity.token);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.mqtt_password);
}

void test_S5_H04_network_change_on_an_enrolled_device_keeps_identity_and_mapping(void)
{
    enroll();
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_EQUAL_STRING("workshop", settings.settings.ssid);
    TEST_ASSERT_EQUAL_UINT(1, device.restart_count);
    /* Identity, mapping and journal are not touched at all. */
    TEST_ASSERT_EQUAL_UINT(0, identity.save_count);
    TEST_ASSERT_EQUAL_UINT(0, config.save_count);
    TEST_ASSERT_EQUAL_UINT(0, config.clear_count);
    TEST_ASSERT_TRUE(identity.identity.enrolled);
    TEST_ASSERT_EQUAL_STRING("issued-user", identity.identity.mqtt_user);
    TEST_ASSERT_EQUAL_STRING(LOCKER_UUID, identity.identity.locker_uuid);
    TEST_ASSERT_TRUE(config.has);
}

void test_S6_H10_configure_on_an_enrolled_device_keeps_the_stored_broker_url(void)
{
    enroll();
    const lc_setup_request_t setup = request(); /* names another broker */

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_EQUAL_STRING("workshop", settings.settings.ssid);
    TEST_ASSERT_EQUAL_STRING("mqtts://enrolled-with.example", settings.settings.broker_url);
}

void test_S6_H11_wifi_alone_is_accepted_on_an_enrolled_device(void)
{
    enroll();
    lc_setup_request_t wifi_only;
    memset(&wifi_only, 0, sizeof(wifi_only));
    snprintf(wifi_only.ssid, sizeof(wifi_only.ssid), "third-network");
    snprintf(wifi_only.wifi_password, sizeof(wifi_only.wifi_password), "correct horse");

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &wifi_only));
    TEST_ASSERT_EQUAL_STRING("third-network", settings.settings.ssid);
    TEST_ASSERT_EQUAL_STRING("mqtts://enrolled-with.example", settings.settings.broker_url);

    /* A broker given with it is ignored, even one that would be invalid on a fresh unit. */
    snprintf(wifi_only.broker_url, sizeof(wifi_only.broker_url), "http://not-mqtts");
    snprintf(wifi_only.token, sizeof(wifi_only.token), "ignored");
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &wifi_only));
    TEST_ASSERT_EQUAL_STRING("mqtts://enrolled-with.example", settings.settings.broker_url);

    /* The Wi-Fi itself is still checked. */
    wifi_only.ssid[0] = '\0';
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, lc_commission_apply(&commission, &wifi_only));
    TEST_ASSERT_EQUAL_STRING("third-network", settings.settings.ssid);
}

void test_S5_H05_enrollment_fields_are_ignored_on_an_enrolled_device(void)
{
    enroll();
    lc_setup_request_t setup = request();
    snprintf(setup.token, sizeof(setup.token), "another-token");

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_EQUAL_STRING("", identity.identity.token);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.bootstrap_user);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.bootstrap_password);
    TEST_ASSERT_FALSE(identity.identity.enrollment_pending);

    /* And they are not required either. */
    lc_setup_request_t network_only;
    memset(&network_only, 0, sizeof(network_only));
    snprintf(network_only.ssid, sizeof(network_only.ssid), "third-network");
    snprintf(network_only.wifi_password, sizeof(network_only.wifi_password), "correct horse");
    snprintf(network_only.broker_url, sizeof(network_only.broker_url), "mqtts://broker.example");
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &network_only));
    TEST_ASSERT_EQUAL_STRING("third-network", settings.settings.ssid);
    TEST_ASSERT_EQUAL_UINT(0, identity.save_count);
}

void test_S5_H06_pending_enrollment_refuses_new_settings_until_reset(void)
{
    identity.identity.enrollment_pending = true;
    snprintf(identity.identity.token, sizeof(identity.identity.token), "spent-token");
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_RESET_REQUIRED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_RESET_REQUIRED, last_reply);
    assert_nothing_stored();
    TEST_ASSERT_EQUAL_STRING("spent-token", identity.identity.token);

    TEST_ASSERT_EQUAL_INT(LC_RESET_DONE, lc_commission_reset(&commission));
    TEST_ASSERT_FALSE(identity.identity.enrollment_pending);
}

void test_S5_H07_reset_clears_identity_and_mapping_and_keeps_the_journal(void)
{
    enroll();

    TEST_ASSERT_EQUAL_INT(LC_RESET_DONE, lc_commission_reset(&commission));

    TEST_ASSERT_FALSE(identity.identity.enrolled);
    TEST_ASSERT_FALSE(identity.identity.enrollment_pending);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.mqtt_user);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.mqtt_password);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.locker_uuid);
    TEST_ASSERT_EQUAL_STRING("", identity.identity.token);
    /* The broker session identity is not reused; a new one is made at the next start. */
    TEST_ASSERT_EQUAL_STRING("", identity.identity.client_id);
    TEST_ASSERT_FALSE(config.has);
    TEST_ASSERT_FALSE(settings.has);
    TEST_ASSERT_EQUAL_UINT(1, device.restart_count);
    TEST_ASSERT_TRUE(fake_trace_first("identity.save") < fake_trace_first("system.restart"));
    TEST_ASSERT_TRUE(fake_trace_first("config.clear") < fake_trace_first("system.restart"));
    /* There is no journal port: a reset has no way to erase command history. */

    /* A reset that cannot be stored does not restart into a half-cleared state. */
    setUp();
    enroll();
    identity.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_RESET_FAILED, lc_commission_reset(&commission));
    TEST_ASSERT_EQUAL_UINT(0, device.restart_count);
}

void test_S6_H15_reset_wipes_everything_keeps_the_journal_publishes_nothing_and_reports_a_partial_wipe(void)
{
    enroll();
    TEST_ASSERT_EQUAL_INT(LC_RESET_DONE, lc_commission_reset(&commission));
    TEST_ASSERT_FALSE(identity.identity.enrolled);
    TEST_ASSERT_FALSE(config.has);
    TEST_ASSERT_FALSE(settings.has);
    /* Offline, so nothing is published; the journal is not reachable from here at all. */
    TEST_ASSERT_EQUAL_UINT(0, outbound.id_count);

    /*
     * The mapping cannot be cleared: the settings stay, so the next boot finishes
     * the wipe. The unit still restarts, and says it was partial.
     */
    setUp();
    enroll();
    config.clear_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_RESET_PARTIAL, lc_commission_reset(&commission));
    TEST_ASSERT_FALSE(identity.identity.enrolled);
    TEST_ASSERT_TRUE(settings.has);
    TEST_ASSERT_EQUAL_UINT(0, settings.clear_count);
    TEST_ASSERT_EQUAL_UINT(1, device.restart_count);

    /* So when the settings cannot be cleared, after the mapping was. */
    setUp();
    enroll();
    settings.clear_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_RESET_PARTIAL, lc_commission_reset(&commission));
    TEST_ASSERT_EQUAL_UINT(1, config.clear_count);
    TEST_ASSERT_EQUAL_UINT(1, device.restart_count);
}

/* Beyond the catalogue: the one reply goes out on the channel the request came in on. */
void test_the_reply_goes_to_the_requesting_channel(void)
{
    lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED,
                          lc_commission_apply_from(&commission, LC_COMMISSION_CHANNEL_PORTAL, &setup));
    TEST_ASSERT_EQUAL_UINT(1, reply_count);
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_CHANNEL_PORTAL, last_channel);

    setUp();
    snprintf(setup.broker_url, sizeof(setup.broker_url), "http://not-mqtts");
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID,
                          lc_commission_apply_from(&commission, LC_COMMISSION_CHANNEL_PORTAL, &setup));
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_CHANNEL_PORTAL, last_channel);

    setUp();
    setup = request();
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_CHANNEL_CONSOLE, last_channel);
}

void test_S5_H08_offline_message_is_published_before_the_restart_when_online(void)
{
    enroll();
    lc_commission_set_online(&commission, true);
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_EQUAL_UINT(1, outbound.accepted[FAKE_OFFLINE]);
    TEST_ASSERT_EQUAL_INT(LC_OFFLINE_SHUTDOWN, outbound.offline_reason);
    TEST_ASSERT_TRUE(fake_trace_first("outbound.offline") < fake_trace_first("system.restart"));

    /* Offline, there is nobody to tell. */
    setUp();
    enroll();
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_EQUAL_UINT(0, outbound.attempts[FAKE_OFFLINE]);
    TEST_ASSERT_EQUAL_UINT(1, device.restart_count);

    /* A reset says goodbye as well. */
    setUp();
    enroll();
    lc_commission_set_online(&commission, true);
    TEST_ASSERT_EQUAL_INT(LC_RESET_DONE, lc_commission_reset(&commission));
    TEST_ASSERT_EQUAL_UINT(1, outbound.accepted[FAKE_OFFLINE]);
    TEST_ASSERT_TRUE(fake_trace_first("outbound.offline") < fake_trace_first("system.restart"));
}

void test_S5_H09_new_commands_are_refused_from_the_moment_settings_are_accepted(void)
{
    enroll();
    const lc_setup_request_t setup = request();

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, lc_commission_apply(&commission, &setup));

    TEST_ASSERT_EQUAL_UINT(1, stop_count);
    TEST_ASSERT_TRUE(fake_trace_first("commission.stop_commands") >
                     fake_trace_first("settings.save"));
    TEST_ASSERT_TRUE(fake_trace_first("commission.stop_commands") <
                     fake_trace_first("system.restart"));

    setUp();
    enroll();
    TEST_ASSERT_EQUAL_INT(LC_RESET_DONE, lc_commission_reset(&commission));
    TEST_ASSERT_EQUAL_UINT(1, stop_count);
    TEST_ASSERT_TRUE(fake_trace_first("commission.stop_commands") >
                     fake_trace_first("identity.save"));
    TEST_ASSERT_TRUE(fake_trace_first("commission.stop_commands") <
                     fake_trace_first("system.restart"));
}

void test_a_failed_save_does_not_leave_the_device_refusing_commands(void)
{
    const lc_setup_request_t setup = request();

    settings.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_EQUAL_UINT(0, stop_count);

    settings.save_ok = true;
    identity.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &setup));
    TEST_ASSERT_EQUAL_UINT(0, stop_count);

    setUp();
    enroll();
    identity.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_RESET_FAILED, lc_commission_reset(&commission));
    TEST_ASSERT_EQUAL_UINT(0, stop_count);
}

static lc_commission_result_t apply_trace(const char *endpoint, const char *header)
{
    lc_setup_request_t setup = request();
    snprintf(setup.trace_endpoint, sizeof(setup.trace_endpoint), "%s", endpoint);
    snprintf(setup.trace_header, sizeof(setup.trace_header), "%s", header);
    return lc_commission_apply(&commission, &setup);
}

void test_S9_H15_the_collector_is_stored_when_it_is_given_and_valid(void)
{
    static const struct {
        const char *endpoint;
        const char *header;
    } BAD[] = {
        {"http://collector.example", ""},      {"https://", ""},
        {"collector.example", ""},             {"", "Name=value"},
        {"off", "Name=value"},                 {"https://collector.example", "no equals sign"},
        {"https://collector.example", "=value"}, {"https://collector.example", "A=b\r\nC: d"},
    };

    for (size_t i = 0; i < sizeof(BAD) / sizeof(BAD[0]); ++i) {
        TEST_ASSERT_EQUAL_INT_MESSAGE(LC_COMMISSION_INVALID,
                                      apply_trace(BAD[i].endpoint, BAD[i].header), BAD[i].endpoint);
    }
    assert_nothing_stored();
    TEST_ASSERT_EQUAL_UINT(0, trace.save_count + trace.clear_count);

    lc_setup_request_t unterminated = request();
    memset(unterminated.trace_header, 'x', sizeof(unterminated.trace_header));
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_INVALID, lc_commission_apply(&commission, &unterminated));

    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, apply_trace("https://collector.example", "Key=a=b"));
    TEST_ASSERT_EQUAL_STRING("https://collector.example", trace.settings.endpoint);
    TEST_ASSERT_EQUAL_STRING("Key=a=b", trace.settings.header);

    /* An enrolled unit that moves to another network keeps it, and can take or drop one. */
    enroll();
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, apply_trace("", ""));
    TEST_ASSERT_TRUE(trace.has);
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, apply_trace("off", ""));
    TEST_ASSERT_FALSE(trace.has);

    lc_commission_allow_plaintext(&commission, true);
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, apply_trace("http://192.168.1.2:4318", ""));
    TEST_ASSERT_EQUAL_STRING("http://192.168.1.2:4318", trace.settings.endpoint);

    /* A key that could not be removed is reported, and nothing else changes. */
    lc_setup_request_t moved = request();
    snprintf(moved.ssid, sizeof(moved.ssid), "other-network");
    snprintf(moved.trace_endpoint, sizeof(moved.trace_endpoint), "off");
    trace.clear_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVE_FAILED, lc_commission_apply(&commission, &moved));
    TEST_ASSERT_TRUE(trace.has);
    TEST_ASSERT_TRUE(strcmp(settings.settings.ssid, "other-network") != 0);

    /* No traces is no reason to keep a unit off its network. */
    trace.save_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_COMMISSION_SAVED, apply_trace("https://other.example", ""));
}

void test_S9_H16_a_reset_removes_the_collector_before_the_network_settings(void)
{
    enroll();
    trace.has = true;
    TEST_ASSERT_EQUAL_INT(LC_RESET_DONE, lc_commission_reset(&commission));
    TEST_ASSERT_FALSE(trace.has);
    TEST_ASSERT_FALSE(settings.has);

    /* A collector key that stays is found by the next start, because the settings stay too. */
    enroll();
    trace.has = true;
    trace.clear_ok = false;
    TEST_ASSERT_EQUAL_INT(LC_RESET_PARTIAL, lc_commission_reset(&commission));
    TEST_ASSERT_TRUE(settings.has);
}

int main(void)
{
    UNITY_BEGIN();
    RUN_TEST(test_S5_H01_valid_settings_are_saved_then_acknowledged_then_the_restart_is_requested);
    RUN_TEST(test_S5_H02_invalid_settings_are_rejected_and_nothing_is_saved);
    RUN_TEST(test_the_longest_ssid_and_wifi_password_are_saved);
    RUN_TEST(test_S5_H19_a_development_build_also_accepts_a_plain_mqtt_broker);
    RUN_TEST(test_S5_H03_store_failure_produces_no_acknowledgement_and_no_restart);
    RUN_TEST(test_failed_identity_save_leaves_the_old_network_and_the_old_bootstrap);
    RUN_TEST(test_failed_identity_save_on_a_blank_device_leaves_it_unconfigured);
    RUN_TEST(test_a_failed_save_does_not_leave_the_device_refusing_commands);
    RUN_TEST(test_S5_H20_an_unreadable_identity_refuses_settings_and_stores_nothing);
    RUN_TEST(test_a_device_with_no_stored_identity_is_set_up_as_not_enrolled);
    RUN_TEST(test_S5_H04_network_change_on_an_enrolled_device_keeps_identity_and_mapping);
    RUN_TEST(test_S6_H10_configure_on_an_enrolled_device_keeps_the_stored_broker_url);
    RUN_TEST(test_S6_H11_wifi_alone_is_accepted_on_an_enrolled_device);
    RUN_TEST(test_S5_H05_enrollment_fields_are_ignored_on_an_enrolled_device);
    RUN_TEST(test_S5_H06_pending_enrollment_refuses_new_settings_until_reset);
    RUN_TEST(test_S5_H07_reset_clears_identity_and_mapping_and_keeps_the_journal);
    RUN_TEST(test_S6_H15_reset_wipes_everything_keeps_the_journal_publishes_nothing_and_reports_a_partial_wipe);
    RUN_TEST(test_the_reply_goes_to_the_requesting_channel);
    RUN_TEST(test_S5_H08_offline_message_is_published_before_the_restart_when_online);
    RUN_TEST(test_S5_H09_new_commands_are_refused_from_the_moment_settings_are_accepted);
    RUN_TEST(test_S9_H15_the_collector_is_stored_when_it_is_given_and_valid);
    RUN_TEST(test_S9_H16_a_reset_removes_the_collector_before_the_network_settings);
    return UNITY_END();
}
