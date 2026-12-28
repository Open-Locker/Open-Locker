#pragma once

#include <stdbool.h>

/* The line of the bus adapter whose far end the bridge takes. */
typedef struct {
    int rs485_uart_num;
    int rs485_tx_pin;
    int rs485_rx_pin;
    int baud_rate;
} lc_panel_bridge_config_t;

/*
 * Starts the bridge to the panel simulator (scripts/panel_sim.py). Call it
 * after the RS485 UART is set up: it adds a second UART to the same two pins.
 */
bool lc_panel_bridge_start(const lc_panel_bridge_config_t *config);
