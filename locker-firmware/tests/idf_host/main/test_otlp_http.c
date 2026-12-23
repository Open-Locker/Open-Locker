#include <string.h>

#include "Mockesp_http_client.h"
#include "lc_otlp_http/otlp_http.h"
#include "unity.h"

/* The collector adapter against a CMock mock of the real esp_http_client.h. */

#define TRACES "https://collector.test/v1/traces"
#define LOGS "https://collector.test/v1/logs"

static int fake_client;
#define CLIENT ((esp_http_client_handle_t) & fake_client)

static esp_http_client_handle_t check_config(const esp_http_client_config_t *config, int calls)
{
    (void)calls;
    TEST_ASSERT_EQUAL_STRING(TRACES, config->url);
    TEST_ASSERT_EQUAL_INT(HTTP_METHOD_POST, config->method);
    /* The certificate is checked, and a redirect cannot take the key elsewhere. */
    TEST_ASSERT_NOT_NULL(config->crt_bundle_attach);
    TEST_ASSERT_FALSE(config->skip_cert_common_name_check);
    TEST_ASSERT_TRUE(config->disable_auto_redirect);
    TEST_ASSERT_EQUAL_INT(-1, config->max_authorization_retries);
    return CLIENT;
}

static void expect_post(const char *body, esp_err_t result)
{
    esp_http_client_set_header_ExpectAndReturn(CLIENT, "Content-Type", "application/json", ESP_OK);
    esp_http_client_set_header_ExpectAndReturn(CLIENT, "Key", "a=b", ESP_OK);
    esp_http_client_set_post_field_ExpectAndReturn(CLIENT, body, (int)strlen(body), ESP_OK);
    esp_http_client_perform_ExpectAndReturn(CLIENT, result);
}

static int post(const char *url, const char *header)
{
    return lc_otlp_http_post(
        &(lc_otlp_post_t){.url = url, .header = header, .body = "{}", .length = 2});
}

static void test_both_documents_go_over_one_verified_connection(void)
{
    Mockesp_http_client_Init();
    esp_http_client_init_Stub(check_config);
    expect_post("{}", ESP_OK);
    esp_http_client_get_status_code_ExpectAndReturn(CLIENT, 200);
    TEST_ASSERT_EQUAL_INT(200, post(TRACES, "Key=a=b"));

    esp_http_client_set_url_ExpectAndReturn(CLIENT, LOGS, ESP_OK);
    expect_post("{}", ESP_OK);
    esp_http_client_get_status_code_ExpectAndReturn(CLIENT, 503);
    TEST_ASSERT_EQUAL_INT(503, post(LOGS, "Key=a=b"));

    esp_http_client_cleanup_ExpectAndReturn(CLIENT, ESP_OK);
    lc_otlp_http_close();
    lc_otlp_http_close();
    Mockesp_http_client_Verify();
}

static void test_a_failed_exchange_closes_the_connection_and_has_no_status(void)
{
    Mockesp_http_client_Init();
    esp_http_client_init_Stub(check_config);
    expect_post("{}", ESP_FAIL);
    /* The status of the exchange before this one. */
    esp_http_client_get_status_code_ExpectAndReturn(CLIENT, 200);
    esp_http_client_cleanup_ExpectAndReturn(CLIENT, ESP_OK);
    TEST_ASSERT_EQUAL_INT(0, post(TRACES, "Key=a=b"));
    Mockesp_http_client_Verify();
}

/* ESP-IDF reports a 401 as an error of the exchange when it cannot answer the challenge. */
static void test_a_refused_key_is_reported_as_401(void)
{
    Mockesp_http_client_Init();
    esp_http_client_init_Stub(check_config);
    expect_post("{}", ESP_ERR_NOT_SUPPORTED);
    esp_http_client_get_status_code_ExpectAndReturn(CLIENT, 401);
    esp_http_client_cleanup_ExpectAndReturn(CLIENT, ESP_OK);
    TEST_ASSERT_EQUAL_INT(401, post(TRACES, "Key=a=b"));
    Mockesp_http_client_Verify();
}

/* This suite builds without CONFIG_LC_ALLOW_PLAINTEXT_MQTT, as a release does. */
static void test_a_release_build_sends_nothing_over_plain_http(void)
{
    Mockesp_http_client_Init();
    TEST_ASSERT_EQUAL_INT(0, post("http://collector.test/v1/traces", ""));
    Mockesp_http_client_Verify();
}

void otlp_http_tests(void);
void otlp_http_tests(void)
{
    RUN_TEST(test_both_documents_go_over_one_verified_connection);
    RUN_TEST(test_a_failed_exchange_closes_the_connection_and_has_no_status);
    RUN_TEST(test_a_refused_key_is_reported_as_401);
    RUN_TEST(test_a_release_build_sends_nothing_over_plain_http);
}
