#pragma once

#include <stdbool.h>

/* Who the device is to the broker, and how it reaches the network. */

#define LC_CLIENT_ID_MAX 39
#define LC_CREDENTIAL_MAX 128
#define LC_UUID_SIZE 37
#define LC_SSID_MAX 32
#define LC_WIFI_PASSWORD_MIN 8
#define LC_WIFI_PASSWORD_MAX 64
#define LC_BROKER_URL_MAX 192
#define LC_TRACE_ENDPOINT_MAX 192
#define LC_TRACE_HEADER_MAX 255

typedef struct {
    char client_id[LC_CLIENT_ID_MAX + 1];
    bool enrolled;
    /* Set before the one-time token is sent; cleared when its reply is stored. */
    bool enrollment_pending;
    /* Only until enrollment succeeds. */
    char bootstrap_user[LC_CREDENTIAL_MAX + 1];
    char bootstrap_password[LC_CREDENTIAL_MAX + 1];
    char token[LC_CREDENTIAL_MAX + 1];
    /* Issued by the backend. */
    char mqtt_user[LC_CREDENTIAL_MAX + 1];
    char mqtt_password[LC_CREDENTIAL_MAX + 1];
    char locker_uuid[LC_UUID_SIZE];
} lc_identity_t;

typedef struct {
    bool configured;
    char ssid[LC_SSID_MAX + 1];
    char wifi_password[LC_WIFI_PASSWORD_MAX + 1];
    /* Must start with mqtts://; mqtt:// only on a development build (ADR-0072). */
    char broker_url[LC_BROKER_URL_MAX + 1];
} lc_network_settings_t;

/*
 * Where traces and logs go (ADR-0092). A record of its own: a unit that was set
 * up before tracing keeps its network settings.
 */
typedef struct {
    /* Base URL of an OTLP/HTTP collector, without /v1/traces. Must start with https://. */
    char endpoint[LC_TRACE_ENDPOINT_MAX + 1];
    /* One optional `Name=value` request header, such as an API key. Secret. */
    char header[LC_TRACE_HEADER_MAX + 1];
} lc_trace_settings_t;

/*
 * The secrets printed on a unit's label (ADR-0074): the setup network's name,
 * its WPA2 passphrase and the setup password of the Security 2 session. Written
 * once when the unit is flashed; never changed by a reset.
 */
#define LC_SETUP_PASSPHRASE_MAX 63
#define LC_SETUP_PASSWORD_MAX 63
typedef struct {
    char ssid[LC_SSID_MAX + 1];
    char passphrase[LC_SETUP_PASSPHRASE_MAX + 1];
    char setup_password[LC_SETUP_PASSWORD_MAX + 1];
} lc_setup_secrets_t;

/* What an installer submits. The bootstrap fields and the token matter only before enrollment. */
typedef struct {
    char ssid[LC_SSID_MAX + 1];
    char wifi_password[LC_WIFI_PASSWORD_MAX + 1];
    char broker_url[LC_BROKER_URL_MAX + 1];
    char bootstrap_user[LC_CREDENTIAL_MAX + 1];
    char bootstrap_password[LC_CREDENTIAL_MAX + 1];
    char token[LC_CREDENTIAL_MAX + 1];
    /* Optional. Empty leaves the stored trace settings alone; LC_TRACE_OFF removes them. */
    char trace_endpoint[LC_TRACE_ENDPOINT_MAX + 1];
    char trace_header[LC_TRACE_HEADER_MAX + 1];
} lc_setup_request_t;

#define LC_TRACE_OFF "off"

/* The answer of the backend to a registration. */
typedef struct {
    bool success;
    char mqtt_user[LC_CREDENTIAL_MAX + 1];
    char mqtt_password[LC_CREDENTIAL_MAX + 1];
    char locker_uuid[LC_UUID_SIZE];
} lc_provisioning_reply_t;
