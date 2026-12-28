/*
 * The start of the Wi-Fi station against mocked ESP-IDF drivers. The router
 * shows the name that is set here (issue #440).
 */
#include <string.h>

#include "Mockesp_event.h"
#include "Mockesp_netif.h"
#include "Mockesp_timer.h"
#include "Mockesp_wifi.h"
#include "Mockesp_wifi_default.h"
#include "esp_netif_sntp.h"
#include "lc_net_wifi/wifi.h"
#include "unity.h"

static int station_storage;
#define STATION ((esp_netif_t *)&station_storage)

static const lc_network_settings_t SETTINGS = {
    .configured = true, .ssid = "Bench", .wifi_password = "password"};

static uint8_t mac[6];
static esp_err_t mac_result;
static esp_err_t hostname_result;
static char hostname[33];
static bool named_before_start;
static int starts;

/* The mock of esp_netif leaves these two out. No test gets as far as an address. */
ESP_EVENT_DEFINE_BASE(IP_EVENT);
esp_err_t esp_netif_sntp_init(const esp_sntp_config_t *config)
{
    (void)config;
    return ESP_FAIL;
}

static esp_err_t read_mac(wifi_interface_t interface, uint8_t out[6], int calls)
{
    (void)calls;
    TEST_ASSERT_EQUAL(WIFI_IF_STA, interface);
    memcpy(out, mac, sizeof(mac));
    return mac_result;
}

static esp_err_t record_hostname(esp_netif_t *netif, const char *name, int calls)
{
    (void)calls;
    TEST_ASSERT_EQUAL_PTR(STATION, netif);
    strlcpy(hostname, name, sizeof(hostname));
    return hostname_result;
}

static esp_err_t record_start(int calls)
{
    (void)calls;
    named_before_start = hostname[0] != '\0';
    starts++;
    return ESP_OK;
}

static bool start(void)
{
    hostname[0] = '\0';
    named_before_start = false;
    starts = 0;

    Mockesp_event_Init();
    Mockesp_netif_Init();
    Mockesp_timer_Init();
    Mockesp_wifi_Init();
    Mockesp_wifi_default_Init();

    esp_timer_create_IgnoreAndReturn(ESP_OK);
    esp_netif_init_IgnoreAndReturn(ESP_OK);
    esp_event_loop_create_default_IgnoreAndReturn(ESP_OK);
    esp_event_handler_register_IgnoreAndReturn(ESP_OK);
    esp_netif_create_default_wifi_sta_IgnoreAndReturn(STATION);
    esp_netif_set_hostname_Stub(record_hostname);
    esp_wifi_init_IgnoreAndReturn(ESP_OK);
    esp_wifi_set_storage_IgnoreAndReturn(ESP_OK);
    esp_wifi_get_mac_Stub(read_mac);
    esp_wifi_set_mode_IgnoreAndReturn(ESP_OK);
    esp_wifi_set_config_IgnoreAndReturn(ESP_OK);
    esp_wifi_start_Stub(record_start);

    return lc_wifi_start(&SETTINGS, NULL, NULL);
}

static void test_the_station_has_a_name_with_the_end_of_its_mac(void)
{
    memcpy(mac, (const uint8_t[]){0x24, 0x6f, 0x28, 0x01, 0x0f, 0xa2}, sizeof(mac));
    mac_result = ESP_OK;
    hostname_result = ESP_OK;

    TEST_ASSERT_TRUE(start());
    TEST_ASSERT_EQUAL_STRING("open-locker-0fa2", hostname);
    /* The router gets the name with the request for an address. */
    TEST_ASSERT_TRUE(named_before_start);
}

static void test_a_station_without_a_readable_mac_still_starts(void)
{
    mac_result = ESP_FAIL;
    hostname_result = ESP_OK;

    TEST_ASSERT_TRUE(start());
    TEST_ASSERT_EQUAL_STRING("open-locker", hostname);
    TEST_ASSERT_EQUAL(1, starts);
}

static void test_a_refused_name_does_not_stop_the_station(void)
{
    mac_result = ESP_OK;
    hostname_result = ESP_FAIL;

    TEST_ASSERT_TRUE(start());
    TEST_ASSERT_EQUAL(1, starts);
}

void wifi_tests(void);
void wifi_tests(void)
{
    RUN_TEST(test_the_station_has_a_name_with_the_end_of_its_mac);
    RUN_TEST(test_a_station_without_a_readable_mac_still_starts);
    RUN_TEST(test_a_refused_name_does_not_stop_the_station);
}
