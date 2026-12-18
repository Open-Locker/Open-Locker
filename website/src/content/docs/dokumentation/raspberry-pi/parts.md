---
title: Parts
description: What to buy for a locker bank with a Raspberry Pi controller.
sidebar:
  order: 2
---

These are the parts for one cabinet with one RS485 lock panel. The full list, with larger
panels, is in the [hardware list](/dokumentation/hardware/). Supplier
links are examples only, and we have no affiliate relationship with any supplier.

## Controller parts

| Part | Quantity | Requirement | Example |
| --- | --- | --- | --- |
| Raspberry Pi | 1 | Pi 4 with 4 GB of RAM: our build uses it. A Pi 3 or Pi 5 should work, because they run a 64-bit OS and the client image is built for `arm64`, but they have not been tried | No fixed supplier |
| microSD card | 1 | For Raspberry Pi OS Lite (64-bit). No size or brand has been tested | No fixed supplier |
| USB-to-RS485 adapter | 1 | Connects the Pi to the panel. The client sets 9600 baud, 8N1 | [Waveshare USB to RS485](https://www.amazon.de/dp/B0B87D9LNC) |
| 12 V to 5 V DC-DC converter | 1 | Powers the Pi from the cabinet's 12 V supply. Check that it can give the current your Pi model needs; see [Power](/dokumentation/raspberry-pi/wiring/#power) | [Example converter](https://www.amazon.de/dp/B09PFV3SWN) |

## Lock panel and locks

| Part | Quantity | Requirement |
| --- | --- | --- |
| RS485 lock panel | 1 or more | SY-800R with 8, 18, 24 or 50 channels, DIP-switch address, door feedback. The protocol is in [ADR-0071](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md). Other panels may differ. One panel per bus is supported. The client accepts several DIP addresses, but several panels on one bus are not measured on hardware yet |
| Lock with door feedback | 1 per compartment | The panel times the release pulse; the client only sends commands |
| 12 V DC power supply | 1 per cabinet | Size it for the locks that can release at the same time, plus the panel and the Pi |

Current client images do not support the Waveshare `Modbus RTU Relay (D)` board. Use the lock
panel in its place.

## Shared cabinet parts

Wire, cable duct, ferrules, the DC jack and the GX16 connectors are the ones in the
[common components](/dokumentation/hardware/#common-components).

## Tools you need

- A computer with [Raspberry Pi Imager](https://www.raspberrypi.com/software/), to write the
  operating system to the card.
- A multimeter, to check the 12 V and 5 V outputs and the polarity before you power on.
- A small screwdriver for the terminals.

## Next

[Wire the parts together](/dokumentation/raspberry-pi/wiring/).
