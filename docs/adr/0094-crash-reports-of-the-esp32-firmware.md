# ADR-0094: Crash reports of the ESP32 firmware

## Status

Proposed

## Date

2026-12-22

## Context

A unit that crashes restarts and forgets why. Traces and logs are only in RAM
([ADR-0092](0092-tracing-in-the-esp32-firmware.md)). In a cabinet nobody
watches the console.

- ESP-IDF can write a core dump to a flash partition. It holds the registers and
  the stacks of all tasks.
- A stack can hold the Wi-Fi password or the MQTT password. The flash is not
  encrypted before [#387](https://github.com/Open-Locker/Open-Locker/issues/387).
- The flash layout cannot change over the air.

## Decision

1. The flash layout has a partition `coredump` of 128 KiB at `0x660000`. Its
   flag `encrypted` takes effect when flash encryption is on.
2. Only a development build writes core dumps. A release build can do so after
   #387, without a new layout.
3. Every build logs at the start why the last run ended, if a
   crash, a watchdog or a low supply voltage ended it.
4. After a crash, a development build also logs the reason, the task, the
   address, the calls and the firmware hash. A collector gets these log lines
   like any other.
5. The core dump stays in the partition until the next crash. The firmware does
   not send it.

## Rationale

The log lines hold addresses and no memory contents, so they are safe to send.
Together with the ELF file of the build they show the line of code. A core dump
of a unit in bench mode took 16,992 bytes, so 128 KiB leaves room for the tasks
of Wi-Fi, MQTT and updates.

## Alternatives Considered

### Alternative A: Write core dumps in every build now

- Pros: a crash in a pilot unit is easy to explain.
- Cons: passwords on an unencrypted flash, in one more place.
- Why not chosen: it waits for #387.

### Alternative B: Print the core dump on the console

- Pros: no partition.
- Cons: lost when nobody listens.
- Why not chosen: a unit in service has no cable.

## Consequences

### Positive

- The reason for a restart is in the log. A unit with a collector also sends it.

### Negative

- 128 KiB of flash. A development build uses a few KiB more internal RAM.
- Until #387, a release build logs only the type of the restart, not the place in
  the code.

### Risks

- A crash before ESP-IDF has prepared the partition leaves no core dump.
- The collector is not a complete record of restarts. A unit in bench mode sends
  nothing, and a full log ring drops its oldest lines (ADR-0092).

## Rollout / Migration

New boards get the partition when they are flashed over USB.

## Confirmation

- On the bench: a forced watchdog restart logs the reason with the blocked task,
  and `esp-coredump` decodes the partition.
- CI builds the release image; `CONFIG_ESP_COREDUMP_ENABLE_TO_NONE` is set in it.

## Supersedes / Superseded By

- Supersedes: none (adds a partition to the layout of ADR-0091)
- Superseded by: none

## References

- Related issues: #455, #387
- [ESP-IDF v6.1, core dump](https://docs.espressif.com/projects/esp-idf/en/v6.1/esp32s3/api-guides/core_dump.html):
  "when using a custom partition table, you need to declare the core dump
  partition"
