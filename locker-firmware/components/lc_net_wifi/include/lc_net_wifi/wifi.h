#pragma once

#include <stdbool.h>
#include <stdint.h>

#include "lc_domain/identity.h"

/*
 * Wi-Fi station and wall-clock time. Joins the network the settings name,
 * keeps rejoining with a growing pause after a loss, and syncs the clock over
 * SNTP once it has an address. The certificate checks of the MQTT connection
 * need that clock, so nothing connects to the broker before it is valid.
 */

/* Called from the system event task when the station gains or loses its address. */
typedef void (*lc_wifi_state_cb)(void *ctx, bool up);

/*
 * Brings up the network stack and the Wi-Fi driver, once. Neither the station
 * nor an access point is started: the caller picks one (lc_wifi_start_station()
 * here, or the setup network, which sets the mode itself). False when it cannot
 * be done at all.
 */
bool lc_wifi_init(lc_wifi_state_cb callback, void *ctx);

/*
 * Starts the station on an initialised driver. The network sees it as
 * `open-locker-` and the last four digits of its MAC address.
 */
bool lc_wifi_start_station(const lc_network_settings_t *settings);

/* lc_wifi_init() and lc_wifi_start_station(). */
bool lc_wifi_start(const lc_network_settings_t *settings, lc_wifi_state_cb callback, void *ctx);

/* The clock has been set by SNTP. */
bool lc_wifi_time_valid(void);

/* Seconds since 1970-01-01 UTC. Only meaningful when lc_wifi_time_valid(). */
int64_t lc_wifi_unix_seconds(void);
