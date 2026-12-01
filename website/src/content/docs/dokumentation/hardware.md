---
title: Hardware (Bill of Materials)
description: Suggested parts list for an Open-Locker test cabinet build.
sidebar:
  order: 5
---

This document lists a suggested Bill of Materials (BOM) for an Open-Locker
test cabinet build.

It reflects the hardware used in the current Raspberry Pi based setup and
documents the cabinet-independent electrical parts first. An ESP-based build is
planned, but it is not yet validated.

## Scope

This BOM focuses on:

- controller and communication hardware
- relay and lock control hardware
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
- Current client images drive the RS485 lock panel. The Waveshare relay board
  listed below works only with the legacy image `client-v1.0.0-beta.1`, which
  depends on its Waveshare-specific flash and digital-input behavior. See
  [ADR-0089](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md) and
  [`docs/adr/0004-waveshare-hardware-flash-and-supported-boards.md`](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0004-waveshare-hardware-flash-and-supported-boards.md).
- Cable lengths depend on cabinet size and wire routing.
- Power supply sizing depends on the number of compartments, locks, and relay
  boards in the final cabinet.
- This BOM is a documented example of how the project was built. It is not a
  guarantee for a specific supplier, brand, or part revision.

## Build Profiles

### Raspberry Pi Based Build

This is the currently used and validated build profile.

### ESP-Based Build

This build profile is planned, but not yet validated. Separate from the plan below, there is
[bench firmware for an ESP32 with an RS485 lock panel](/dokumentation/esp32/), which uses other parts
than this page lists.

One reason for planning this variant is that the Raspberry Pi based setup was
not always reliable in our tests and occasionally dropped out.

At a high level, the cabinet-side hardware is expected to stay similar:

- lock hardware
- relay hardware
- wiring
- connectors
- power distribution

No controller board has been chosen for the ESP-based build yet.

For builds with up to 8 compartments, the board's onboard 8 relays and 8
digital inputs are the planned starting point.

For builds with more than 8 compartments, add one or more external Waveshare
`Modbus RTU Relay (D)` boards over RS485.

## Recommended Connection Board

We recommend using the Open-Locker connection board from the repository to make
the cabinet wiring easier.

Recommended variant:

- [`hardware/connection-board-cut-out_3_5`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/connection-board-cut-out_3_5)

This is the 3.5 mm terminal variant. It is easier to wire and service than
direct point-to-point wiring.

Per Modbus board / connection board, this design typically uses:

- 10x 2-pin PCB screw terminal connectors
- 13x 4-pin PCB screw terminal connectors

Example connector set:

- 3.5 mm PCB screw terminal connectors
  [example link](https://de.aliexpress.com/item/1005008051970362.html)

PCB manufacturing reference:

- We ordered our PCBs from [JLCPCB](https://jlcpcb.com/).

### Other PCB layouts in this repository

All KiCad projects live under [`hardware/`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/). Besides the recommended
`connection-board-cut-out_3_5` variant above, the repository also contains:

- [`hardware/connection-board-cut-out_2_54`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/connection-board-cut-out_2_54)
  (2.54 mm terminal pitch)
- [`hardware/mtu-connection-board`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/mtu-connection-board)
- [`hardware/mtu-connection-board-large`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/mtu-connection-board-large)

Pick the layout that matches your connector pitch, compartment count, and
mechanical constraints.

### 3D-printed spacers and adapters

Optional printable parts for lock mounting and PCB standoffs are maintained as
OpenSCAD sources under [`hardware/models/`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/models), for example
spacer variants for FIT0620-style cabinet locks (`spacer1.scad`, `spacer2.scad`)
and a PCB mounting adapter (`pcb_mounting_adapter.scad`). Export STL locally or
add pre-generated STL files to the repository when they are available.
Quantities and material depend on your cabinet layout.

The same mechanical spacing and mounting can be solved in other ways—for
example with cut-to-size wood, sheet stock, or other shop-made brackets—depending
on your tools and cabinet. The Open-Locker reference builds used the 3D-printed
parts described here.

## Common Components

These parts are shared by both build profiles unless noted otherwise.

| Item | Typical quantity | Notes | Example link |
| --- | --- | --- | --- |
| 8-channel Modbus RTU relay board with digital inputs | 1 per up to 8 compartments | Legacy image `client-v1.0.0-beta.1` only. Current images use the [RS485 lock panel](/dokumentation/raspberry-pi/parts/#lock-panel-and-locks) instead. Each compartment needs one relay output and one digital input. | [Waveshare relay board](https://www.amazon.de/dp/B0CRKPYVSN) |
| 12 V cabinet lock with feedback switch | 1 per compartment | Use a lock variant with an integrated status or detection switch if possible. Exact mounting depends on the cabinet material and door design. | [Example A](https://www.amazon.de/dp/B07B9WMKG2), [Example B](https://www.amazon.de/dp/B071WBDFZR) |
| Rectifier diode `1N4007` | 1 per lock | Recommended as a flyback protection diode across inductive 12 V loads such as cabinet locks. | [Example diodes](https://www.amazon.de/Doradus-100pcs-1n4007-in4007-Gleichrichterdiode/dp/B01D2UEBSQ?source=ps-sl-shoppingads-lpcontext&ref_=fplfs&psc=1&smid=A32CPP7DOUV3) |
| 12 V DC power supply | 1 per cabinet | Size the power supply for the maximum number of simultaneously active locks plus controller and relay board overhead. | [Example PSU](https://www.amazon.de/dp/B07GFFG1BQ) |
| Internal cabinet wire | as needed | Choose the wire length based on cabinet geometry and routing paths. | [Example wire](https://www.amazon.de/dp/B0BHSVC7HP) |
| Ferrules, 0.34 mm2 | as needed | Recommended for clean and reliable termination on screw terminals. | [Example ferrules](https://www.amazon.de/dp/B0DJ759X65) |
| 2-pin plug connectors, 2.5 mm pitch | optional | Optional. Can be replaced with direct soldered wire connections if preferred. | [Example connectors](https://www.amazon.de/dp/B07QM13SRX) |
| Panel-mount DC barrel jack, 5.5 x 2.1 mm | 1 per cabinet | Useful for bringing external 12 V power into the cabinet enclosure. | [Example DC jack](https://www.amazon.de/dp/B0F24DFZHF) |
| 4-pole GX16 connector set | optional | Useful when electrically linking multiple cabinets together. | [Example GX16 connector](https://www.amazon.de/-/en/Aiqeer-Aviation-Thread-Connector-Female/dp/B09WXZNKXN/) |
| Connection board, 3.5 mm terminal variant | as needed | Recommended to simplify cabinet wiring. Use the design from `hardware/connection-board-cut-out_3_5`. | [Repository design](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/connection-board-cut-out_3_5) |
| 3.5 mm PCB screw terminal set for the connection board | 1 set per connection board | Typical population: 10x 2-pin and 13x 4-pin connectors per board. | [Example terminal set](https://de.aliexpress.com/item/1005008051970362.html) |
| Short-run cabinet wire between connection board and relay board | as needed | Speaker wire or similar stranded wire is acceptable for short runs. Use wire suitable for up to 12 V / 2 A for the intended path. | No fixed supplier |

## Raspberry Pi Specific Components

These parts are only required for the currently used Raspberry Pi based build.
Current client images drive the RS485 lock panel, not the Waveshare relay
board. See [Raspberry Pi parts](/dokumentation/raspberry-pi/parts/) for the
full list.

| Item | Typical quantity | Notes | Example link |
| --- | --- | --- | --- |
| Raspberry Pi 4 or 5 | 1 per cabinet controller | The current build uses a Raspberry Pi 4 with 4 GB RAM. | No fixed supplier |
| USB to RS485 adapter | 1 | Connects the Raspberry Pi to the RS485 lock panel, or to the relay board on the legacy image. | [Waveshare USB to RS485 adapter](https://www.amazon.de/dp/B0B87D9LNC) |
| 12 V to 5 V DC-DC converter | 1 | Used to power the Raspberry Pi from the cabinet's 12 V supply. | [Example DC-DC converter](https://www.amazon.de/dp/B09PFV3SWN) |

## ESP-Based Build Status

The ESP-based build is not yet finalized.

For now, treat the following as stable:

- lock hardware
- relay board requirement
- connection board recommendation
- internal cabinet wiring approach
- basic 12 V power distribution
- planned expansion path for more than 8 compartments: external Waveshare
  `Modbus RTU Relay (D)` board over RS485

The following items still need a dedicated design and validation step:

- RS485 interface strategy
- controller power conversion and protection
- service and update workflow
- final ESP software and service model

Until that work is complete, this document only provides a validated BOM for
the Raspberry Pi based build.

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
