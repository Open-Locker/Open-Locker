---
title: Parts
description: What to buy for a locker bank with a Raspberry Pi controller.
sidebar:
  order: 2
---

These are the parts for one cabinet with one RS485 lock panel and up to 8 compartments. Supplier
links are examples only, and we have no affiliate relationship with any supplier.

## Controller parts

| Part | Quantity | Requirement | Example |
| --- | --- | --- | --- |
| Raspberry Pi | 1 | A model that runs a 64-bit OS: Pi 3, 4, 5 or Zero 2 W. The client image is built for `arm64` only. Our build uses a Pi 4 with 4 GB of RAM; the other models have not been tried. The Zero 2 W also needs a micro-USB OTG adapter for the USB-A adapter below | No fixed supplier |
| microSD card | 1 | For Raspberry Pi OS Lite (64-bit). No size or brand has been tested | No fixed supplier |
| USB-to-RS485 adapter | 1 | Connects the Pi to the panel. The client sets 9600 baud, 8N1 | [Waveshare USB to RS485](https://www.amazon.de/dp/B0B87D9LNC) |
| 12 V to 5 V DC-DC converter | 1 | Powers the Pi from the cabinet's 12 V supply. Check that it can give the current your Pi model needs; see [Power](/dokumentation/raspberry-pi/wiring/#power) | [Example converter](https://www.amazon.de/dp/B09PFV3SWN) |

## Lock panel and locks

| Part | Quantity | Requirement |
| --- | --- | --- |
| RS485 lock panel | 1 per bus | 8 channels, DIP-switch address, door feedback. The protocol is in [ADR-0071](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md). The ESP32 bench uses an SY-800R. Others may differ. One panel per bus is supported |
| Lock with door feedback | 1 per compartment | The panel times the release pulse; the client only sends commands |
| 12 V DC power supply | 1 per cabinet | Size it for the locks that can release at the same time, plus the panel and the Pi |

The Waveshare `Modbus RTU Relay (D)` board in the
[hardware list](/dokumentation/hardware/#common-components) is not supported by current client
images. Use the lock panel in its place.

## Shared cabinet parts

Wire, ferrules, the DC jack and the GX16 connectors are the ones in the
[common components](/dokumentation/hardware/#common-components). The connection boards there
were designed for the Waveshare relay board. Whether the 1N4007 flyback diodes in that list
suit this panel has not been tested.

## Tools you need

- A computer with [Raspberry Pi Imager](https://www.raspberrypi.com/software/), to write the
  operating system to the card.
- A multimeter, to check the 12 V and 5 V outputs and the polarity before you power on.
- A small screwdriver for the terminals.

## Next

[Wire the parts together](/dokumentation/raspberry-pi/wiring/).
