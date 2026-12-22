---
title: Wiring
description: Connect the ESP32, the RS485 converter, the lock panel and the locks.
sidebar:
  order: 3
---

When you finish this page, the ESP32 reaches the lock panel over RS485 and the reset
button is connected. The pins are the build defaults. There are no photos of the bench
yet, so compare terminal names with the documentation of your own boards.

## Wiring diagram

```mermaid
flowchart LR
    laptop[Laptop] -- USB --> esp[ESP32 D1 mini]
    button[Reset button] -- "GPIO 4 and GND" --> esp
    esp -- "GPIO 17 to RXD<br/>GPIO 16 to TXD<br/>3V3 to VCC, GND to GND" --> xy[XY-485 converter]
    xy -- "A to A, B to B" --> panel[SY-800R lock panel<br/>board address 1]
    psu[12 V supply] -- "12 V" --> panel
    psu -- "12 V" --> power[Power converter]
    power -- "Permanent power" --> esp
    panel -- "channel 1" --> lock[Lock with door feedback]
```

## ESP32 to RS485 converter

| ESP32 | XY-485 |
| --- | --- |
| GPIO 17 (UART 2 TX) | RXD |
| GPIO 16 (UART 2 RX) | TXD |
| 3V3 | VCC |
| GND | GND |

These pins are the same on the ESP32-S3. UART 0 carries the USB console and cannot be used for the bus. To use other pins, change
them with `idf.py menuconfig`, under **Locker RS485 serial line**.

An ESP32-S3 board has two USB functions. Use the USB-serial port (CH343) for the console and for
flashing. The native USB port of the chip carries only the simulated panel.

## Converter to lock panel

1. Connect A of the converter to A of the panel, and B to B.
2. Set the panel's DIP switches to board address 1. How the switches map to an address is
   in the seller's documentation for the panel.

The firmware talks at 9600 baud, 8N1 by default. The bench panel answers at those settings,
in about 265 ms against a 1500 ms reply deadline. The
[Reference](/dokumentation/esp32/reference/#serial-line-and-timing) lists every setting.

## Reset button

Connect a push button from GPIO 4 to GND. The firmware uses the internal pull-up, so you
need no resistor. To use another pin, change **Locker reset button** in `idf.py menuconfig`.
The build refuses strapping, flash, input-only, console and RS485 pins.

## Power

- **Panel and locks:** the bench panel connects directly to a 12 V supply. If you use another
  panel, check its voltage in the seller's documentation.
- **ESP32:** on the bench, a power converter connects the ESP32 to the same 12 V supply. Never
  connect 12 V directly to the ESP32 board: check that the converter's output suits the board's
  power pin. The converter's model and ratings are not documented yet, and this is a bench
  setup, not a designed supply for a cabinet.
- **USB:** the flashing and bench test pages switch the panel supply off, so USB has to power
  the ESP32 during those steps. Check your board's documentation before you connect USB and
  the power converter at the same time.
- **RS485 converter:** the ESP32's 3V3 powers the XY-485.
- **Flyback diodes:** whether this panel needs a 1N4007 across each 12 V lock has not been
  tested. The [hardware list](/dokumentation/hardware/) does not include them.

## Before you power on

- [ ] The supply measures 12 V, and that is right for your panel and locks.
- [ ] The power converter's output suits the ESP32 board's power pin. Measure it before you
      connect the ESP32.
- [ ] A goes to A and B to B.
- [ ] RXD and TXD are not swapped. GPIO 17 goes to RXD.
- [ ] The converter's VCC goes to 3V3 and its GND to the ESP32's GND.
- [ ] The panel is set to board address 1.
- [ ] Nothing behind the door of channel 1 can be damaged if the lock releases.

Keep the panel supply off until the [bench test](/dokumentation/esp32/bench-test/). The
firmware is designed to send nothing to the panel while it boots, but the hardware check
for that has no signed-off result.

## If the bus stays silent

See [Troubleshooting](/dokumentation/esp32/troubleshooting/#symptom-cause-fix). A converter
wired so that it only echoes requests makes all doors read as open, and unlocks never get
an acknowledgement.

## Next

[Flash the firmware](/dokumentation/esp32/flashing/).
