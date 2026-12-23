# ADR-0091: ESP32-S3 with PSRAM as the only firmware target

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
- Only the classic ESP32 has run with a real lock panel. No unit of either chip
  is deployed.

## Decision

1. `esp32s3` is the only target. The build stops for each other chip.
2. The firmware drops the classic ESP32 now, before the hardware acceptance of
   the S3 on a real panel. That acceptance stays a condition for the first
   locker in service.
3. The S3 needs at least 8 MB of flash. `partitions.csv` holds this layout:

   | Name | Offset | Size |
   | --- | --- | --- |
   | partition table | `0xC000` | `0x1000` |
   | `nvs` | `0xD000` | `0x6000` |
   | `otadata` | `0x13000` | `0x2000` |
   | `phy_init` | `0x15000` | `0x1000` |
   | `nvs_keys` (encrypted) | `0x16000` | `0x1000` |
   | `lc_setup` | `0x17000` | `0x3000` ([ADR-0088](0088-esp32-setup-secrets-partition.md)) |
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

One chip needs one layout, one pin list and one set of tests. Traces need PSRAM,
which the classic boards do not have. No unit is deployed, so nobody loses a
working locker.

Slots of 3 MB leave room for tracing, signatures and later features. The space
costs nothing now and cannot be added later. The addresses below `0x20000`
stay as in ADR-0078, and its reasons for two equal slots without a `factory`
slot still apply.

The journal keeps its size. ADR-0081 estimates six million commands, and a
larger region makes the erase at start longer.

`malloc()` with a fallback moves the large TLS buffers out with no code of ours.
The mbedTLS option "External SPIRAM" has no fallback: TLS would stop when PSRAM
is missing.

The test of ESP-IDF calls `abort()` when the PSRAM fails. On the bench, a forced
failure gave 23 restarts in 12 s, and no door could open.

## Alternatives Considered

### Alternative A: Keep the 4 MB layout on the S3

- Pros: a smaller flash chip is sufficient.
- Cons: half of the flash stays unused for the life of the unit.
- Why not chosen: no S3 unit is deployed, so a larger layout is free today.

### Alternative B: Use a module without PSRAM

- Pros: 85 °C without ECC, lower cost.
- Cons: traces and logs would share internal RAM with the unlock path.
- Why not chosen: the team wants tracing in the firmware (ADR-0092).

### Alternative C: Keep the classic ESP32 until the S3 has run on a real panel

- Pros: the only setup proven on a real panel stays available.
- Cons: two layouts, two pin lists, two lock files, and code paths without
  PSRAM. All of this would go away again soon.
- Why not chosen: the product uses only the S3.

## Consequences

### Positive

- Internal RAM is free for the network and the unlock path.
- An N8R8 and an N16R8 run the same image.
- Each check of the firmware counts for the chip that ships.

### Negative

- The firmware no longer runs on the ESP32 D1 mini of the bench. A test on a real
  panel needs an S3 board.
- A 16 MB module leaves its upper half unused.
- PSRAM support takes about 8 KiB of internal RAM.

### Risks

- A unit with a defective PSRAM sends no traces, so only its console shows the
  defect.
- PSRAM content is not encrypted until flash encryption is on (#387).
- RS485 signals, reply times and heat are not proven on the S3 before a run on
  a real panel. The bench results of the classic ESP32 do not prove them.

## Rollout / Migration

New boards are flashed over USB. The bootloader starts at `0x0` on the S3, not
at `0x1000`. A classic ESP32 on the bench keeps its last firmware. It gets no new
version.

## Confirmation

- S7-H01 and S7-H02: the pin list.
- CI builds `esp32s3`, and the build stops for `esp32`.
- `test_a_defective_psram_is_not_given_to_the_heap` in the ESP-IDF host tests. On
  the bench, a unit with a forced failure starts once and opens the lock.
- On the bench: the boot log shows `Adding pool of 7680K of PSRAM`, and
  `diagnostics` shows the lowest free internal RAM (HW-C9).
- Groups A to F of the hardware acceptance on a real panel.

## Supersedes / Superseded By

- Supersedes: [ADR-0078](0078-esp32-flash-layout.md) (the flash layout)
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
