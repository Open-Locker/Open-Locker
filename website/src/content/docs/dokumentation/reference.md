---
title: Reference
description: API specification, MQTT contracts, hardware bill of materials, and further documents.
sidebar:
  order: 7
---

## API

- **OpenAPI specification**: served live by the running backend at
  `/docs/api.json` (Scramble, generated from the controllers)
- **App communication** (REST + WebSocket events, payloads, client flow):
  [App Communication Guide](https://github.com/Open-Locker/Open-Locker/blob/main/docs/app_communication.md)

## MQTT

- **Canonical protocol contract** (AsyncAPI + JSON schemas):
  [`docs/asyncapi/`](https://github.com/Open-Locker/Open-Locker/tree/main/docs/asyncapi)
- Topic structure and message/transaction IDs:
  [ADR-0002](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0002-mqtt-message-id-and-transaction-id-separation.md)
- Typed outbound publishers in the backend:
  [ADR-0008](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0008-typed-outbound-mqtt-publisher-services.md)
- Broker authentication: `mosquitto-go-auth` against `/api/mosq/*`

## Hardware

- **Bill of Materials (BOM)**: see [Hardware](/dokumentation/hardware/)
- The lock panel must be the `SY-800R` listed there; it is the only panel
  tested with the software (see
  [ADR-0089](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md))
- 3D models: [`hardware/`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware)

## Architecture decision records

All architecture decisions are documented as ADRs:
[`docs/adr/`](https://github.com/Open-Locker/Open-Locker/tree/main/docs/adr)

## Internal documents

Further internal documentation (integration plans, detailed analyses) lives in
the repository under
[`docs/`](https://github.com/Open-Locker/Open-Locker/tree/main/docs).
