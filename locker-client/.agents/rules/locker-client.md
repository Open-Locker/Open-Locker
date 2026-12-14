---
description: locker-client architecture, hardware safety and checks
globs: locker-client/**
alwaysApply: false
---

# locker-client

TypeScript service on a Raspberry Pi. It bridges MQTT commands from the
backend to the RS485 lock board. Hexagonal layout (ADR-0024): `src/domain`
and `src/application` hold the rules, `src/ports` the interfaces, and
`src/adapters` the MQTT, serial, RS485, persistence and simulator code.

## Hardware safety

These rules protect real doors. A break is a release blocker.

- The lock board sits behind the protocol-neutral `LockerBusPort` (ADR-0089).
  Code outside `src/adapters/rs485/` and `src/adapters/serial/` knows nothing
  about frames or registers.
- Serial operations run one at a time. An unlock goes ahead of polling
  (ADR-0063).
- An unlock that may have reached the board is never sent again
  automatically. Only an unlock whose request never left the client may be
  retried (`src/domain/errors.ts`).
- Command handling survives a restart without a second unlock: keep the
  deduplication and the persisted command state (ADR-0041, ADR-0046).

## MQTT contract

- Messages follow `docs/asyncapi/mqtt.yaml` and its schemas (ADR-0015).
  Contract tests in `tests/contract/` validate them; extend them with every
  payload change.
- `slaveId` and `modbus_connected` are wire names only. Keep them in payloads
  and use RS485 terms everywhere else.

## Checks

- `pnpm check` (typecheck, oxfmt, oxlint) and `pnpm test` (builds, then runs
  `node --test` on `dist/`).
- Tests sit in `tests/` by layer: `unit`, `application`, `handlers`,
  `contract`, `integration`, `simulator`. Test the hardware path with the
  simulator adapter, never with a real board.
