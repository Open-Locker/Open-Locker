---
title: Referenz
description: Konfiguration, Umgebungsvariablen, serielle Einstellungen und gespeicherte Dateien des Locker Clients auf dem Raspberry Pi.
sidebar:
  order: 9
---

## Umgebungsvariablen

Diese in `locker-client/.env` setzen. Die vollständige Liste mit Kommentaren steht in
[`.env.example`](https://github.com/Open-Locker/Open-Locker/blob/main/locker-client/.env.example).

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `LOCKER_CLIENT_IMAGE_TAG` | `latest` | Image-Tag. Siehe [Image wählen](/de/dokumentation/raspberry-pi/install/#image-wählen) |
| `PROVISIONING_TOKEN` | leer | Einmaliges Token. Wird nur gelesen, solange `data/` keinen Login enthält |
| `MQTT_DEFAULT_USERNAME`, `MQTT_DEFAULT_PASSWORD` | Beispielwerte | Bootstrap-Login für die Registrierung: `MQTT_PROVISIONING_USERNAME` und `MQTT_PROVISIONING_PASSWORD` des Backends |
| `MQTT_BROKER_URL` | `mqtts://mqtt.example.com:8883` | Broker. Produktion nimmt nur `mqtts://` |
| `MQTT_CLIENT_ID` | erzeugt | Optionale feste MQTT-Sitzungs-ID |
| `WATCHTOWER_POLL_INTERVAL` | `300` | Sekunden zwischen den Prüfungen von Watchtower auf ein neues Image |
| `TZ` | `UTC` | Zeitzone des Logs |
| `LOG_LEVEL` | `info` | Detailgrad des Logs |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | nicht gesetzt | Optionaler Collector für Traces und Logs. Ohne ihn wird nichts exportiert |

## `locker-config.yml`

| Schlüssel | Standard | Bedeutung |
| --- | --- | --- |
| `serial.port` | `/dev/ttyACM0` | Adapterpfad im Container. Die einzige serielle Einstellung |
| `mqtt.cleanSession` | `false` | Broker-Sitzung über Neuverbindungen behalten |
| `mqtt.keepaliveSeconds` | `60` | MQTT-Keepalive |
| `mqtt.reconnectPeriodMs` | `5000` | Wartezeit zwischen Neuverbindungen |
| `mqtt.connectTimeoutMs` | `30000` | Verbindungs-Timeout |
| `mqtt.maxReconnectAttempts` | `0` | `0` heißt ohne Grenze |

Adaptertyp, Rückmeldepolarität, Fachzuordnung und Heartbeat-Intervall stehen nicht in dieser Datei.
Das Backend sendet sie, und der Client speichert sie in `data/`.

## Serielle Leitung und Zeiten

Das Panel legt diese Werte fest, sie lassen sich also nicht ändern.

| Einstellung | Wert |
| --- | --- |
| Baudrate | 9600 |
| Rahmen | 8 Datenbits, keine Parität, 1 Stoppbit, keine Flusskontrolle |
| Antwortfrist | 1500 ms. Die Antwort auf eine Entriegelung dauert etwa 500 ms |
| Ruhezeit, die eine Antwort beendet | 25 ms |
| Pause zwischen Anfragen | 50 ms |
| Neuverbindung | 5 Versuche im Abstand von 5 s, dann 60 s Pause |

## Felder im Admin-Panel

| Feld | Werte |
| --- | --- |
| **Hardware-Adapter** | **RS485-Schließfachboard**. Andere Werte lehnt der Client ab |
| **Slave-ID** | Die DIP-Adresse des Panels, 1 bis 31 |
| **Adresse** | Der Kanal minus 1: Kanal 1 ist `0` |
| **Polarität der Schlossrückmeldung** | **Aktives Signal bedeutet: Tür schließt** oder **Aktives Signal bedeutet: Tür öffnet** |

## Dateien in `data/`

| Datei | Inhalt |
| --- | --- |
| `.mqtt-client-id` | Feste MQTT-Sitzungs-ID |
| `.mqtt-credentials.json` | Der MQTT-Login des Clients aus der Registrierung |
| `.runtime-config-overlay.json` | Die Zuordnung, die das Backend gesendet hat |
| `.mqtt-dedup-state.json` | Bearbeitete Nachrichten, Ergebnisse von Kommandos und noch nicht gesendete Antworten |
| `.locker-client.lock` | Sperre, die einen Client pro Ordner erlaubt. Liegen lassen |

Der Client schreibt diese Dateien mit Modus `600`. Den Ordner auf `700` halten.

## Exit-Codes

| Code | Bedeutung |
| --- | --- |
| `0` | Normaler Stopp |
| `1` | Schwerer Fehler. Das Log nennt ihn |
| `75` | Ein anderer Client hält `data/` |

## Weiterlesen

- [RS485-Schließfachboard im Client](https://github.com/Open-Locker/Open-Locker/blob/main/locker-client/docs/rs485-lock-board.md)
- [ADR-0089: RS485-Schließfachboard hinter einem protokollneutralen Bus-Port](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md)
- [MQTT-Vertrag](https://github.com/Open-Locker/Open-Locker/tree/main/docs/asyncapi)
