#pragma once

/*
 * The pins this firmware must not use (ADR-0074, ADR-0091), as constant
 * expressions so the build can reject a bad choice with _Static_assert.
 *
 * LC_PIN_RESERVED_* are the pins the chip uses itself: a peripheral on one
 * would stop the start, the flash or the console.
 *
 * ESP32: 0, 2, 5, 12 and 15 are strapping pins (their level at reset selects
 * the boot mode); 6 to 11 are the flash; 1 and 3 are the console UART; 20, 24
 * and 28 to 31 do not exist.
 */
#define LC_PIN_RESERVED_ESP32(pin)                                                          \
    ((pin) < 0 || (pin) > 39 || (pin) == 0 || (pin) == 1 || (pin) == 2 || (pin) == 3 ||     \
     (pin) == 5 || ((pin) >= 6 && (pin) <= 11) || (pin) == 12 || (pin) == 15 ||             \
     (pin) == 20 || (pin) == 24 || ((pin) >= 28 && (pin) <= 31))

/*
 * ESP32-S3: 0, 3, 45 and 46 are strapping pins; 19 and 20 are the native USB
 * port; 22 to 25 do not exist; 26 to 32 are the flash and PSRAM; 33 to 37 are
 * the Octal PSRAM of an R8 module; 43 and 44 are the console UART.
 */
#define LC_PIN_RESERVED_ESP32S3(pin)                                                        \
    ((pin) < 0 || (pin) > 48 || (pin) == 0 || (pin) == 3 || (pin) == 19 || (pin) == 20 ||   \
     ((pin) >= 22 && (pin) <= 37) || ((pin) >= 43 && (pin) <= 46))

/*
 * The reset button has an internal pull-up and is wired to ground. A pin that
 * cannot do that would miss or fake a press: 34 to 39 of the ESP32 are input
 * only, with no pull-up. Every usable pin of the ESP32-S3 has one.
 */
#define LC_BUTTON_NO_PULL_UP_ESP32(pin) ((pin) > 33)
#define LC_BUTTON_NO_PULL_UP_ESP32S3(pin) 0

/* `chip` is ESP32 or ESP32S3. The RS485 and the configured console pins are passed in. */
#define LC_BUTTON_PIN_REJECTED(chip, pin, rs485_tx, rs485_rx, console_tx, console_rx)       \
    (LC_PIN_RESERVED_##chip(pin) || LC_BUTTON_NO_PULL_UP_##chip(pin) || (pin) == (rs485_tx) || \
     (pin) == (rs485_rx) || (pin) == (console_tx) || (pin) == (console_rx))
