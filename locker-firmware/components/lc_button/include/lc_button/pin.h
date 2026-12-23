#pragma once

/*
 * The pins this firmware must not use (ADR-0074, ADR-0091), as constant
 * expressions so the build can reject a bad choice with _Static_assert.
 *
 * LC_PIN_RESERVED is true for the pins the chip uses itself: a peripheral on one
 * would stop the start, the flash or the console. On the ESP32-S3, 0, 3, 45 and
 * 46 are strapping pins; 19 and 20 are the native USB port; 22 to 25 do not
 * exist; 26 to 32 are the flash and PSRAM; 33 to 37 are the Octal PSRAM of an R8
 * module; 43 and 44 are the console UART.
 */
#define LC_PIN_RESERVED(pin)                                                                \
    ((pin) < 0 || (pin) > 48 || (pin) == 0 || (pin) == 3 || (pin) == 19 || (pin) == 20 ||   \
     ((pin) >= 22 && (pin) <= 37) || ((pin) >= 43 && (pin) <= 46))

/* For the reset button. The RS485 and the configured console pins are passed in. */
#define LC_BUTTON_PIN_REJECTED(pin, rs485_tx, rs485_rx, console_tx, console_rx)             \
    (LC_PIN_RESERVED(pin) || (pin) == (rs485_tx) || (pin) == (rs485_rx) ||                  \
     (pin) == (console_tx) || (pin) == (console_rx))
