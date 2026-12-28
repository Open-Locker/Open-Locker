/* The start of lc_usb_console against a mocked UART driver. */
#include <string.h>

#include "Mockuart.h"
#include "freertos/FreeRTOS.h"
#include "freertos/task.h"
#include "lc_usb_console/console.h"
#include "unity.h"

static char calls[8];

static void record(char call)
{
    size_t length = strlen(calls);

    if (length < sizeof(calls) - 1) {
        calls[length] = call;
    }
}

static esp_err_t on_install(uart_port_t port, int rx_size, int tx_size, int queue_size, QueueHandle_t *queue, int flags,
                            int call_count)
{
    record('i');
    return ESP_OK;
}

static esp_err_t on_flush(uart_port_t port, int call_count)
{
    record('f');
    return ESP_OK;
}

static int on_read(uart_port_t port, void *bytes, uint32_t length, TickType_t wait, int call_count)
{
    record('r');
    vTaskSuspend(NULL);
    return 0;
}

static void test_input_from_before_the_driver_is_dropped(void)
{
    static const lc_console_t console;

    Mockuart_Init();
    uart_driver_install_Stub(on_install);
    uart_flush_input_Stub(on_flush);
    uart_read_bytes_Stub(on_read);

    lc_usb_console_start(&console);
    vTaskDelay(pdMS_TO_TICKS(50));

    TEST_ASSERT_EQUAL_STRING("ifr", calls);
}

void usb_console_tests(void);
void usb_console_tests(void)
{
    RUN_TEST(test_input_from_before_the_driver_is_dropped);
}
