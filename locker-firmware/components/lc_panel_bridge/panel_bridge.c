#include "lc_panel_bridge/panel_bridge.h"

#include "sdkconfig.h"

#if CONFIG_LC_PANEL_BRIDGE

#include "driver/uart.h"
#include "driver/usb_serial_jtag.h"
#include "esp_err.h"
#include "esp_log.h"
#include "freertos/FreeRTOS.h"
#include "freertos/task.h"

#define BUFFER_SIZE 512
#define CHUNK_SIZE 128
#define TASK_STACK_SIZE 3072
/* Above the owner task: a late byte would look like the end of a frame. */
#define TASK_PRIORITY 8
#define POLL_MS 2

static const char *TAG = "lc_panel_bridge";

static uart_port_t far_end;

static void bridge_task(void *arg)
{
    (void)arg;
    uint8_t bytes[CHUNK_SIZE];

    for (;;) {
        int length = uart_read_bytes(far_end, bytes, sizeof(bytes), pdMS_TO_TICKS(POLL_MS));
        if (length > 0) {
            /* With no simulator reading, the bytes are dropped: a panel without power. */
            (void)usb_serial_jtag_write_bytes(bytes, (size_t)length, 0);
        }
        length = usb_serial_jtag_read_bytes(bytes, sizeof(bytes), 0);
        if (length > 0) {
            (void)uart_write_bytes(far_end, bytes, (size_t)length);
        }
    }
}

bool lc_panel_bridge_start(const lc_panel_bridge_config_t *config)
{
    const uart_config_t uart = {
        .baud_rate = config->baud_rate,
        .data_bits = UART_DATA_8_BITS,
        .parity = UART_PARITY_DISABLE,
        .stop_bits = UART_STOP_BITS_1,
        .flow_ctrl = UART_HW_FLOWCTRL_DISABLE,
        .source_clk = UART_SCLK_DEFAULT,
    };
    usb_serial_jtag_driver_config_t usb = {.tx_buffer_size = BUFFER_SIZE, .rx_buffer_size = BUFFER_SIZE};

    /* UART 0 is the console, so the other one of 1 and 2 is free. */
    far_end = config->rs485_uart_num == UART_NUM_1 ? UART_NUM_2 : UART_NUM_1;

    esp_err_t err = uart_driver_install(far_end, BUFFER_SIZE, BUFFER_SIZE, 0, NULL, 0);
    if (err == ESP_OK) {
        err = uart_param_config(far_end, &uart);
    }
    if (err == ESP_OK) {
        /* Crossed over: what the bus adapter sends is what this UART receives. */
        err = uart_set_pin(far_end, config->rs485_rx_pin, config->rs485_tx_pin, UART_PIN_NO_CHANGE,
                           UART_PIN_NO_CHANGE);
    }
    if (err == ESP_OK) {
        err = usb_serial_jtag_driver_install(&usb);
    }
    if (err != ESP_OK ||
        xTaskCreate(bridge_task, "panel_bridge", TASK_STACK_SIZE, NULL, TASK_PRIORITY, NULL) != pdPASS) {
        ESP_LOGE(TAG, "the bridge could not be started: %s", esp_err_to_name(err));
        return false;
    }
    ESP_LOGW(TAG, "BENCH BUILD: the RS485 line goes to a panel simulator over native USB");
    return true;
}

#else

bool lc_panel_bridge_start(const lc_panel_bridge_config_t *config)
{
    (void)config;
    return false;
}

#endif
