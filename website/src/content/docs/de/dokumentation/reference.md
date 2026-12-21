---
title: Referenz
description: API-Spezifikation, MQTT-Verträge, Hardware-Stückliste und weiterführende Dokumente.
sidebar:
  order: 7
---

## API

- **OpenAPI-Spezifikation**: wird vom laufenden Backend live unter
  `/docs/api.json` serviert (Scramble, generiert aus den Controllern)
- **App-Kommunikation** (REST + WebSocket-Events, Payloads, Client-Flow):
  [App Communication Guide](https://github.com/Open-Locker/Open-Locker/blob/main/docs/app_communication.md)

## MQTT

- **Kanonischer Protokollvertrag** (AsyncAPI + JSON-Schemas):
  [`docs/asyncapi/`](https://github.com/Open-Locker/Open-Locker/tree/main/docs/asyncapi)
- Topic-Struktur und Message-/Transaction-IDs:
  [ADR-0002](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0002-mqtt-message-id-and-transaction-id-separation.md)
- Typisierte Outbound-Publisher im Backend:
  [ADR-0008](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0008-typed-outbound-mqtt-publisher-services.md)
- Broker-Authentifizierung: `mosquitto-go-auth` gegen `/api/mosq/*`

## Hardware

- **Stückliste (BOM)**: siehe [Hardware](/de/dokumentation/hardware/)
- Das Schlosspanel muss das dort gelistete `SY-800R` sein; nur dieses Panel
  wurde mit der Software getestet (siehe
  [ADR-0089](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md))
- 3D-Modelle: [`hardware/`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware)

## Architecture Decision Records

Alle Architektur-Entscheidungen sind als ADRs dokumentiert:
[`docs/adr/`](https://github.com/Open-Locker/Open-Locker/tree/main/docs/adr)

## Interne Dokumente

Weitere interne Dokumentation (Integrationspläne, Detailanalysen) liegt im
Repository unter
[`docs/`](https://github.com/Open-Locker/Open-Locker/tree/main/docs).
