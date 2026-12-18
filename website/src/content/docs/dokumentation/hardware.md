---
title: Hardware (Bill of Materials)
description: Suggested parts list for an Open-Locker test cabinet build.
sidebar:
  order: 5
---

This document lists a suggested Bill of Materials (BOM) for an Open-Locker
test cabinet build.

Every build uses the same lock hardware: one or more RS485 lock panels that
drive the locks and read their door feedback. Only the controller differs.
The Raspberry Pi controller is the recommended one.
The RS485 lock panel is not validated with it on hardware yet. The ESP32 controller is bench
firmware and not yet for cabinets in the field.

## Scope

This BOM focuses on:

- controller and communication hardware
- lock panel and lock hardware
- wiring, connectors, and power distribution
- optional parts that simplify assembly and cabinet expansion

This BOM intentionally does not cover cabinet-specific mechanical integration,
for example:

- how locks are mounted into a wooden cabinet
- how locks are mounted into a metal locker
- drilling, brackets, sheet metal work, or reinforcement

Those details depend heavily on the cabinet type and should be documented
separately once there is a repeatable cabinet design.

## General Notes

- Supplier links are examples only. Equivalent parts from other suppliers are
  acceptable unless a specific part is marked as required.
- We currently do not have affiliate relationships with any of the suppliers
  referenced in this document.
- Use neutral technical names when sourcing parts. Marketplace titles often
  contain marketing language that is not useful for documentation.
- The lock panel must speak the protocol the software implements. Only the
  `SY-800R` panel listed below has been tested; other panels may differ. See
  [`docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md`](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md)
  and
  [`docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md`](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md).
- The Waveshare `Modbus RTU Relay (D)` board is no longer supported. Earlier
  versions of this BOM required it. Only the legacy client image
  `client-v1.0.0-beta.1` drives it.
- Cable lengths depend on cabinet size and wire routing.
- Power supply sizing depends on the number of compartments and locks in the
  final cabinet.
- This BOM is a documented example of how the project was built. It is not a
  guarantee for a specific supplier, brand, or part revision.

## Build Profiles

### Raspberry Pi Based Build

This is the recommended build profile. The RS485 lock panel is not
validated with it on hardware yet. The Pi runs the
`locker-client` Docker image and talks to the lock panels through a USB to
RS485 adapter. Several panels can share one bus and work together as one large
locker bank, each with its own DIP address. The client accepts several addresses, but
supports one panel per bus until a poll cycle with several panels is measured
on hardware. The
[Raspberry Pi controller](/dokumentation/raspberry-pi/) section describes the wiring,
installation and commissioning.

### ESP32 Based Build

The ESP32 runs the `locker-firmware` and talks to one lock panel through a
TTL to RS485 converter. It is bench firmware: try it and help finish it, but do not
install it in a cabinet people depend on. See
[the ESP32 controller documentation](/dokumentation/esp32/)
for its status and limits.

One reason for this variant is that the Raspberry Pi based setup was not always
reliable in our tests and occasionally dropped out.

## Common Components

These parts are shared by both build profiles.

| Item | Typical quantity | Notes | Example link |
| --- | --- | --- | --- |
| RS485 lock panel with door feedback | 1 or more, by channel count | Required part. Use the `SY-800R`; it is the only panel model tested with the software. Select a channel variant (`8CH`, `18CH`, `24CH` or `50CH`): the listing preselects a converter, not the panel. For more compartments, select a larger variant. Several panels can share one bus with a unique DIP address each, but the client supports one panel per bus until this is measured on hardware. The ESP32 firmware drives one panel per bus. | [SY-800R lock panel](https://de.aliexpress.com/item/1005004825186472.html) |
| 12 V cabinet lock with feedback switch | 1 per compartment | Use a lock variant with an integrated status or detection switch: select the `4-wire` variant. Check that the lock is rated for your supply. Exact mounting depends on the cabinet material and door design. | [12 V lock, 4-wire](https://de.aliexpress.com/item/1005009353572345.html), [Example B](https://www.amazon.de/dp/B07B9WMKG2), [Example C](https://www.amazon.de/dp/B071WBDFZR) |
| Lock extension cable, SM 2.54 connector | 1 per lock, optional | Connects a lock to the panel without cutting or soldering. Select the length for your cabinet (0.5 m to 5 m). | [Lock extension cable](https://de.aliexpress.com/item/1005001952315573.html) |
| 12 V DC power supply | 1 per cabinet | Size the power supply for the maximum number of simultaneously active locks plus controller and panel overhead. | [Example PSU](https://www.amazon.de/dp/B07GFFG1BQ) |
| Internal cabinet wire | as needed | Choose the wire length based on cabinet geometry and routing paths. | [Example wire](https://www.amazon.de/dp/B0BHSVC7HP) |
| Cable duct, self-adhesive | optional, recommended | Keeps the wires to the locks and between panels tidy and protects them from doors and shelves. Select the size for your cable count. | No fixed supplier |
| RS485 bus cable, twisted pair plus ground | as needed | Use a twisted pair for A and B and one more conductor for GND, for example a 2-pair cable. Connects the controller to the first panel. | No fixed supplier |
| Molex 6-pin cable, `39013063` | 1 per additional panel, optional | Links panels to each other. Select `1xfemale to 1xmale` and the length. | [Molex 6-pin cable](https://de.aliexpress.com/item/1005006265790709.html) |
| Ferrules, 0.34 mm2 | optional | Give clean and reliable terminations on screw terminals. | [Example ferrules](https://www.amazon.de/dp/B0DJ759X65) |
| Panel-mount DC barrel jack, 5.5 x 2.1 mm | 1 per cabinet | Useful for bringing external 12 V power into the cabinet enclosure. | [Example DC jack](https://www.amazon.de/dp/B0F24DFZHF) |
| 4-pole GX16 connector set | optional | Useful when electrically linking multiple cabinets together, for example 12 V and the RS485 bus. | [Example GX16 connector](https://www.amazon.de/-/en/Aiqeer-Aviation-Thread-Connector-Female/dp/B09WXZNKXN/) |

## Raspberry Pi Specific Components

| Item | Typical quantity | Notes | Example link |
| --- | --- | --- | --- |
| Raspberry Pi 4 or 5 | 1 per cabinet controller | The current build uses a Raspberry Pi 4 with 4 GB RAM. | No fixed supplier |
| USB to RS485 adapter | 1 | Connects the Raspberry Pi to the lock panel bus. Configure it by its stable `/dev/serial/by-id/...` path. | [Example USB to RS485 adapter](https://www.amazon.de/dp/B0B87D9LNC) |
| 12 V to 5 V DC-DC converter | 1 | Powers the Raspberry Pi from the cabinet's 12 V supply. | [Example DC-DC converter](https://www.amazon.de/dp/B09PFV3SWN) |

## ESP32 Specific Components

| Item | Typical quantity | Notes | Example link |
| --- | --- | --- | --- |
| ESP32-S3 development board | 1 per cabinet controller | The current build uses the Waveshare `ESP32-S3-DEV-KIT-N8R8` (ESP32-S3-WROOM module, 8 MB flash, 8 MB PSRAM). The firmware was first developed on a classic ESP32. Until the port is done ([#455](https://github.com/Open-Locker/Open-Locker/issues/455)), the documented flashing steps need a classic ESP32 with at least 4 MB flash. Check the [porting status](/dokumentation/esp32-development/#port-to-another-chip) before use. | [Waveshare ESP32-S3 dev kit](https://www.waveshare.com/esp32-s3-dev-kit-n8r8.htm) |
| TTL to RS485 converter, 3.3 V, automatic direction | 1 | Connects the ESP32 UART to the panel bus. It must switch direction automatically, because the firmware drives no DE/RE pin. Check this in the listing before you buy. Power it from the ESP32's 3V3. | [TTL to RS485 converter](https://www.amazon.de/dp/B0H2L2NRWJ) |
| 12 V to 5 V DC-DC converter, USB output | 1 | Powers the ESP32 board over USB from the cabinet's 12 V supply. Select the 12 V input and the USB connector that fits the board. | [DC-DC converter, 5 V 3 A](https://de.aliexpress.com/item/1005007820939213.html) |
| Push button, normally open | 1 | From GPIO 4 to GND. The only way to reset a production build. | No fixed supplier |
| USB data cable | 1 for flashing | Charge-only cables do not work. | No fixed supplier |

For the chip requirements and the alternatives, see
[choosing a chip](/dokumentation/esp32/parts/#choose-a-chip).

## 3D-printed parts

Optional printable parts are maintained under
[`hardware/models/`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/models):

- housing for the controller (`OL Client housing base.3mf`,
  `OL Client housing cover.3mf`, `OL Client housing raspi holder .3mf`)
- a cap (`cap.scad`) and a PCB mounting adapter (`pcb_mounting_adapter.scad`)

To mount the locks, choose one of these two options per build:

- **Lock housing** (`OL Lock housing base.3mf`,
  `OL Lock housing cover left.3mf`, `OL Lock housing cover right.3mf`): looks
  cleaner, but needs more space in the cabinet.
- **Spacers** for FIT0620-style cabinet locks (`spacer1.scad`,
  `spacer2.scad`): OpenSCAD sources with parameters, so they are easier to
  adapt to a cabinet.

Quantities and material depend on your cabinet layout. The same mounting can be
solved in other ways, for example with cut-to-size wood, sheet stock, or other
shop-made brackets.

## Cabinet-Specific Items Not Covered Here

The following topics are intentionally excluded from this BOM because they
depend on the exact cabinet:

- lock brackets and mounting plates
- drilling templates
- door reinforcement
- mounting hardware for wooden cabinets
- mounting hardware for metal lockers
- enclosure cut-outs and finishing work

Document those items in a cabinet-specific build guide once a repeatable
cabinet design exists.

## Disclaimer

This BOM is provided as a practical reference for the Open-Locker project.
Parts and suppliers may change over time. The project does not provide warranty
or supplier guarantees for the listed parts.

## Feedback

If you build an Open-Locker cabinet based on this BOM, we would appreciate your
feedback.

Useful feedback includes:

- which parts worked well
- which parts were hard to source
- compatible alternative parts or suppliers
- cabinet-specific lessons learned
- corrections for quantities, ratings, or wiring assumptions

Community feedback helps us improve this BOM and make future builds easier to
replicate.
