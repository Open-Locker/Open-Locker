#include "lc_otlp_http/otlp_http.h"

#include <stdbool.h>
#include <string.h>

#include "esp_crt_bundle.h"
#include "esp_http_client.h"
#include "sdkconfig.h"

#define TIMEOUT_MS 10000
#define HEADER_NAME_MAX 64
#define STATUS_UNAUTHORIZED 401

static esp_http_client_handle_t client;

static bool url_allowed(const char *url)
{
#if CONFIG_LC_ALLOW_PLAINTEXT_MQTT
    if (strncmp(url, "http://", 7) == 0) {
        return true;
    }
#endif
    return strncmp(url, "https://", 8) == 0;
}

static bool open_client(const char *url)
{
    if (client != NULL) {
        return esp_http_client_set_url(client, url) == ESP_OK;
    }
    const esp_http_client_config_t config = {
        .url = url,
        .method = HTTP_METHOD_POST,
        .timeout_ms = TIMEOUT_MS,
        .crt_bundle_attach = esp_crt_bundle_attach,
        .keep_alive_enable = true,
        /* A redirect would take the key in the header to another server. */
        .disable_auto_redirect = true,
        .max_authorization_retries = -1,
    };
    client = esp_http_client_init(&config);
    return client != NULL;
}

static bool set_headers(const char *header)
{
    char name[HEADER_NAME_MAX + 1];

    if (esp_http_client_set_header(client, "Content-Type", "application/json") != ESP_OK) {
        return false;
    }
    if (header[0] == '\0') {
        return true;
    }
    const char *equals = strchr(header, '=');
    if (equals == NULL || (size_t)(equals - header) > HEADER_NAME_MAX) {
        return false;
    }
    memcpy(name, header, (size_t)(equals - header));
    name[equals - header] = '\0';
    return esp_http_client_set_header(client, name, equals + 1) == ESP_OK;
}

int lc_otlp_http_post(const lc_otlp_post_t *post)
{
    if (!url_allowed(post->url) || !open_client(post->url)) {
        return 0;
    }
    if (!set_headers(post->header) ||
        esp_http_client_set_post_field(client, post->body, (int)post->length) != ESP_OK) {
        lc_otlp_http_close();
        return 0;
    }
    if (esp_http_client_perform(client) != ESP_OK) {
        /* ESP-IDF makes an error of a 401. Another status can be that of the exchange before. */
        const int status = esp_http_client_get_status_code(client);
        lc_otlp_http_close();
        return status == STATUS_UNAUTHORIZED ? status : 0;
    }
    return esp_http_client_get_status_code(client);
}

void lc_otlp_http_close(void)
{
    if (client != NULL) {
        (void)esp_http_client_cleanup(client);
        client = NULL;
    }
}
