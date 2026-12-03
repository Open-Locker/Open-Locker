---
title: Reference
description: Configuration, environment variables, serial settings and stored files of the Raspberry Pi locker client.
sidebar:
  order: 9
---

## Environment variables

Set these in `locker-client/.env`. The full list with comments is in
[`.env.example`](https://github.com/Open-Locker/Open-Locker/blob/main/locker-client/.env.example).

| Variable | Default | Meaning |
| --- | --- | --- |
| `LOCKER_CLIENT_IMAGE_TAG` | `latest` | Image tag. See [Choose the image](/dokumentation/raspberry-pi/install/#choose-the-image) |
| `PROVISIONING_TOKEN` | empty | One-time token. Read only while `data/` has no login |
| `MQTT_DEFAULT_USERNAME`, `MQTT_DEFAULT_PASSWORD` | example values | Bootstrap login for enrollment: the backend's `MQTT_PROVISIONING_USERNAME` and `MQTT_PROVISIONING_PASSWORD` |
| `MQTT_BROKER_URL` | `mqtts://mqtt.example.com:8883` | Broker. Production takes `mqtts://` only |
| `MQTT_CLIENT_ID` | generated | Optional fixed MQTT session ID |
| `WATCHTOWER_POLL_INTERVAL` | `300` | Seconds between Watchtower's checks for a new image |
| `TZ` | `UTC` | Time zone of the log |
| `LOG_LEVEL` | `info` | Log detail |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | not set | Optional collector for traces and logs. Without it, nothing is exported |

## `locker-config.yml`

| Key | Default | Meaning |
| --- | --- | --- |
| `serial.port` | `/dev/ttyACM0` | Adapter path inside the container. The only serial setting |
| `mqtt.cleanSession` | `false` | Keep the broker session across reconnects |
| `mqtt.keepaliveSeconds` | `60` | MQTT keepalive |
| `mqtt.reconnectPeriodMs` | `5000` | Wait between reconnects |
| `mqtt.connectTimeoutMs` | `30000` | Connect timeout |
| `mqtt.maxReconnectAttempts` | `0` | `0` means no limit |

The adapter type, the feedback polarity, the compartment mapping and the heartbeat interval are
not in this file. The backend sends them, and the client stores them in `data/`.

## Serial line and timing

The panel fixes these values, so they cannot be changed.

| Setting | Value |
| --- | --- |
| Baud rate | 9600 |
| Framing | 8 data bits, no parity, 1 stop bit, no flow control |
| Reply deadline | 1500 ms. The unlock reply takes about 500 ms |
| Quiet time that ends a reply | 25 ms |
| Gap between requests | 50 ms |
| Reconnect | 5 attempts, 5 s apart, then 60 s pause |

## Admin panel fields

| Field | Values |
| --- | --- |
| **Hardware adapter** | **RS485 locker board**. Other values are refused by the client |
| **Slave ID** | The panel's DIP address, 1 to 31 |
| **Address** | The channel minus 1: channel 1 is `0` |
| **Lock feedback polarity** | **Active signal means door closing** or **Active signal means door opening** |

## Files in `data/`

| File | Content |
| --- | --- |
| `.mqtt-client-id` | Stable MQTT session ID |
| `.mqtt-credentials.json` | The client's MQTT login from enrollment |
| `.runtime-config-overlay.json` | The mapping the backend sent |
| `.mqtt-dedup-state.json` | Handled messages, command outcomes and responses not yet sent |
| `.locker-client.lock` | Lock that allows one client per folder. Leave it in place |

The client writes these files with mode `600`. Keep the folder at `700`.

## Exit codes

| Code | Meaning |
| --- | --- |
| `0` | Normal stop |
| `1` | Fatal error. The log says which |
| `75` | Another client holds `data/` |

## Further reading

- [RS485 lock board in the client](https://github.com/Open-Locker/Open-Locker/blob/main/locker-client/docs/rs485-lock-board.md)
- [ADR-0089: RS485 lock board behind a protocol-neutral bus port](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md)
- [MQTT contract](https://github.com/Open-Locker/Open-Locker/tree/main/docs/asyncapi)
