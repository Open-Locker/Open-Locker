# ADR-0091: ESP32-S3 with PSRAM as the second firmware target

## Status

Proposed

## Date

2026-12-22

## Context

The team builds the controller on a Waveshare ESP32-S3 board. The firmware runs
only on the classic ESP32 ([ADR-0072](0072-esp32-locker-firmware.md)), and its
flash layout is made for 4 MB ([ADR-0078](0078-esp32-flash-layout.md)). The
layout cannot change over the air, so it must be settled before units ship.

- The ordered board is the `ESP32-S3-DEV-KIT-N8R8`: 8 MB of flash, 8 MB of
  Octal PSRAM. The first board on the bench is an N16R8 with 16 MB of flash.
- PSRAM cannot be used while the flash cache is off, for example during a
  journal write.
- R8 modules are rated to 65 °C. With PSRAM ECC on, the limit is 85 °C and 1/16
  of the PSRAM is lost.
- Only the classic ESP32 has run with a real lock panel.

## Decision

1. `esp32s3` is a second target. `sdkconfig.defaults.esp32s3` holds its
   settings, and CI builds both chips.
2. The classic ESP32 stays until the S3 has passed the hardware acceptance on a
   real panel. A later ADR then drops it.
3. The S3 needs at least 8 MB of flash and uses `partitions_esp32s3.csv`:

   | Name | Offset | Size |
   | --- | --- | --- |
   | `nvs` to `lc_setup` | `0xD000` to `0x1A000` | as in ADR-0078 and ADR-0088 |
   | `ota_0` | `0x20000` | `0x300000` |
   | `ota_1` | `0x320000` | `0x300000` |
   | `journal` | `0x620000` | `0x40000` |
   | `coredump` | `0x660000` | `0x20000` ([ADR-0094](0094-crash-reports-of-the-esp32-firmware.md)) |
   | free | `0x680000` | `0x180000` |

4. PSRAM is on, with ECC. `malloc()` takes blocks above 4 KiB from it and falls
   back to internal RAM.
5. No unlock depends on PSRAM. Task stacks, the command pool, the journal index
   and the MQTT buffers stay in internal RAM. A unit without PSRAM, or with a
   defective one, still starts and opens doors. The firmware tests the PSRAM and
   then adds it to the heap (`lc_psram`). The test of ESP-IDF is off.
6. The build refuses a button or RS485 pin that the chip uses itself
   (`lc_button/pin.h`).

## Rationale

Slots of 3 MB leave room for tracing, signatures and later features. The space
costs nothing now and cannot be added later. The addresses below `0x20000` stay
the same, so the setup secrets go to one address on every chip.

The journal keeps its size. ADR-0081 estimates six million commands, and a
larger region makes the erase at start longer.

`malloc()` with a fallback moves the large TLS buffers out with no code of ours.
The mbedTLS option "External SPIRAM" has no fallback: TLS would stop when PSRAM
is missing.

The test of ESP-IDF calls `abort()` when the PSRAM fails. On the bench, a forced
failure gave 23 restarts in 12 s, and no door could open.

## Alternatives Considered

### Alternative A: Keep the 4 MB layout on the S3

- Pros: one layout for both chips.
- Cons: half of the flash stays unused for the life of the unit.
- Why not chosen: no S3 unit is deployed, so a larger layout is free today.

### Alternative B: Use a module without PSRAM

- Pros: 85 °C without ECC, lower cost.
- Cons: traces and logs would share internal RAM with the unlock path.
- Why not chosen: the team wants tracing in the firmware (ADR-0092).

### Alternative C: Drop the classic ESP32 now

- Pros: one chip to test and document.
- Cons: the only setup proven on a real panel would go.
- Why not chosen: the S3 has no run on a real panel yet.

## Consequences

### Positive

- Internal RAM is free for the network and the unlock path.
- An N8R8 and an N16R8 run the same image.

### Negative

- Two partition tables, two pin lists and two dependency lock files.
- A 16 MB module leaves its upper half unused.
- PSRAM support takes about 8 KiB of internal RAM.

### Risks

- A unit with a defective PSRAM sends no traces, so only its console shows the
  defect.
- PSRAM content is not encrypted until flash encryption is on (#387).
- RS485 signals, reply times and heat are not proven on the S3 before a run on
  a real panel.

## Rollout / Migration

New boards are flashed over USB. The bootloader starts at `0x0` on the S3, not
at `0x1000`. A classic ESP32 keeps its layout.

## Confirmation

- S7-H01 and S7-H02: the pin lists of both chips.
- CI builds `esp32` and `esp32s3`.
- `test_a_defective_psram_is_not_given_to_the_heap` in the ESP-IDF host tests. On
  the bench, a unit with a forced failure starts once and opens the lock.
- On the bench: the boot log shows `Adding pool of 7680K of PSRAM`, and
  `diagnostics` shows the lowest free internal RAM (HW-C9).
- Groups A to F of the hardware acceptance on a real panel.

## Supersedes / Superseded By

- Supersedes: ADR-0078 in part (the flash layout, for the ESP32-S3 only)
- Superseded by: none

## References

- Related issues: #455, #387, #59
- [ESP32-S3-WROOM-1 datasheet](https://documentation.espressif.com/esp32-s3-wroom-1_wroom-1u_datasheet_en.pdf),
  section 1.2: "if the PSRAM ECC function is enabled, the maximum ambient
  temperature can be improved to 85 °C, while the usable size of PSRAM will be
  reduced by 1/16"
- [ESP-IDF v6.1, external RAM](https://docs.espressif.com/projects/esp-idf/en/v6.1/esp32s3/api-guides/external-ram.html),
  Restrictions: "When flash cache is disabled [...] the external RAM also
  becomes inaccessible"
