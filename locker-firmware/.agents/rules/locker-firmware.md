---
description: ESP32 locker firmware architecture, hardware safety and checks
globs: locker-firmware/**
alwaysApply: false
---

# locker-firmware

ESP-IDF firmware that does the job of `locker-client` on an ESP32 (ADR-0072).
Pure logic lives in `components/lc_domain` and `components/lc_application`;
`components/lc_*` adapters wrap MQTT, Wi-Fi, NVS, UART and the RS485 lock
board. `main/` wires them together.

## Hardware safety

These rules protect real doors. A break is a release blocker.

- One owner task runs every use case, including all bus access (ADR-0080).
  Other tasks send it work through the owner queue (`main/owner_queue.c`).
- An unlock goes ahead of polling, and an unlock that may have reached the
  board is never sent again automatically (ADR-0063, ADR-0089).
- The command claim is committed to the journal before the bus call, so a
  restart cannot repeat an unlock (ADR-0070, ADR-0081).

## MQTT contract

- Encoded messages follow `docs/asyncapi/mqtt.yaml` and its schemas
  (ADR-0015). The host gate validates every emitted message against them.
- Release builds connect to the broker with TLS only (ADR-0079).

## Checks

- `python3 scripts/verify.py` runs the static, host and IDF-host gates and
  needs an ESP-IDF shell. `--skip-target` leaves out every ESP-IDF check
  (target build and IDF host tests) and runs the rest; the pre-push hook uses
  it.
- `docs/testing.md` is the test catalogue. A test for a catalogued behavior
  carries its ID in its name, and `verify.py` fails on a missing or unknown
  ID. Keep the 95 % line coverage of the pure components.
