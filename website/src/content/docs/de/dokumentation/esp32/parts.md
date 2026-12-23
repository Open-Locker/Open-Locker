---
title: Teile
description: Was für einen ESP32-gesteuerten Schließfachschrank benötigt wird.
sidebar:
  order: 2
---

Dies ist der Prüfaufbau, auf dem die Firmware entwickelt wird. Es wurde noch kein Produktionsboard
gewählt, die Liste gilt also für einen Testaufbau und ist keine Stückliste für einen Schrank.

## Controller-Teile

| Teil | Anforderung |
| --- | --- |
| ESP32-S3-DEV-KIT-N8R8 oder N16R8 | Mindestens 8 MB Flash, 8 MB PSRAM. Siehe [Board wählen](#board-wählen) |
| XY-485-Wandler | Automatische Richtungsumschaltung, es gibt also keinen DE/RE-Pin anzusteuern. Versorgung über 3V3 des ESP32 |
| USB-Datenkabel | Reine Ladekabel funktionieren nicht. Der USB-Seriell-Chip des Boards ist ein CH343 |
| Taster | Schließer, von GPIO 4 nach GND. Der einzige Weg, einen Production-Build zurückzusetzen |

## Board wählen

Die Firmware läuft nur auf dem ESP32-S3. Der klassische ESP32, etwa der ESP32 D1 mini, wird nicht unterstützt.

Das passende Board ist das [Waveshare ESP32-S3-DEV-KIT-N8R8](https://www.waveshare.com/esp32-s3-dev-kit-n8r8.htm). Die Version `N16R8` hat mehr
Flash, führt dasselbe Image aus und lässt den Rest ungenutzt. Beides legt [ADR-0091](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0091-esp32-s3-as-the-only-firmware-target.md) fest.

**Gelaufen sind:** die Prüfungen für Bus, Kommandos und Journal, auf einem `N16R8` mit
[simuliertem Schlosspanel](/de/dokumentation/esp32-development/#ohne-schlosspanel-arbeiten).
**Nicht gelaufen sind:** ein echtes Schlosspanel, WLAN, MQTT und das Setup-Netzwerk.

- **Flash:** mindestens 8 MB. In weniger passt das
  [Flash-Layout](/de/dokumentation/esp32/reference/#flash-layout) nicht.
- **PSRAM:** 8 MB Octal-PSRAM (`R8`). Darin liegen
  [Traces und Logs](/de/dokumentation/esp32-development/#traces-lesen) und große Netzwerkpuffer. Auch ohne PSRAM öffnet die
  Einheit Schlösser.
- **Temperatur:** `R8`-Module sind bis 65 °C spezifiziert, mit PSRAM-ECC bis 85 °C
  ([Datenblatt](https://documentation.espressif.com/esp32-s3-wroom-1_wroom-1u_datasheet_en.pdf)). Die Firmware schaltet ECC ein.
- **Schlüsselwechsel:** Der S3
  [speichert bis zu drei Schlüssel und kann sie widerrufen](https://docs.espressif.com/projects/esp-idf/en/v6.1/esp32s3/api-reference/system/ota.html),
  sobald Hardware-Secure-Boot aktiv ist
  ([ADR-0084](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0084-esp32-firmware-image-signing.md)).
- **Externe Antenne:** Ein Modul mit Antennenanschluss (`1U`) scheint in einem Metallschrank die
  sicherere Wahl. Das ist eine Einschätzung und wurde nicht getestet.

### Chips vergleichen

Neuere Chips bieten mehr Flash und PSRAM, aber nicht mehr On-Chip-RAM.

| Chip | On-Chip-RAM | Flash | PSRAM | WLAN | Verfügbar mindestens bis |
| --- | --- | --- | --- | --- | --- |
| [ESP32](https://documentation.espressif.com/esp32_datasheet_en.html) | 520 KB | Bis 16 MB | Bis 8 MB, davon 4 MB gleichzeitig eingeblendet | 2,4 GHz | 2031 |
| [ESP32-C3](https://documentation.espressif.com/esp32-c3_datasheet_en.html) | 400 KB | Bis 16 MB | Keiner angegeben | 2,4 GHz | 2033 |
| [ESP32-S3](https://documentation.espressif.com/esp32-s3-wroom-1_wroom-1u_datasheet_en.pdf) | 512 KB | Module mit 4, 8 oder 16 MB | Bis 16 MB | 2,4 GHz | 2033 |
| [ESP32-C6](https://documentation.espressif.com/esp32-c6_datasheet_en.html) | 512 KB | Bis 16 MB | Keiner angegeben | Wi-Fi 6, 2,4 GHz | 2035 |
| [ESP32-C5](https://documentation.espressif.com/esp32-c5_datasheet_en.html) | 384 KB | Bis 32 MB, gemeinsam mit PSRAM | Bis 32 MB, gemeinsam mit Flash | Wi-Fi 6, 2,4 und 5 GHz | 2037 |

Die Jahre addieren die Zusage zum Startdatum in
[Espressifs Longevity-Tabelle](https://www.espressif.com/en/products/longevity-commitment), die Espressif ändern kann.
Der C3 ist günstiger, hat aber weniger RAM und einen Kern mit 160 MHz. C5 und C6 lohnen sich nur, wenn Wi-Fi 6 oder,
beim C5, 5 GHz gebraucht wird.

## Schlosspanel und Schlösser

| Teil | Anforderung |
| --- | --- |
| RS485-Schlosspanel | SY-800R, 8 Kanäle, Board-Adresse 1, mit Türrückmeldung. Das Protokoll steht in [ADR-0071](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md). Nur dieses Panel wurde ausprobiert, andere können abweichen |
| Schloss mit Türrückmeldung | Eines pro Kanal. Der Prüfaufbau nutzt eines auf Kanal 1. Das Panel steuert den Freigabeimpuls, die Firmware sendet nur Kommandos |
| Netzteil | 12 V am Prüfaufbau. Das Panel hängt direkt daran |
| Spannungswandler | Verbindet den ESP32 mit dem 12-V-Netzteil. Seine Ausgangsspannung muss zum Versorgungspin des ESP32-Boards passen. Siehe [Stromversorgung](/de/dokumentation/esp32/wiring/#stromversorgung) |

**Noch nicht geklärt:** das Schlossmodell sowie Modell und Kenndaten des Spannungswandlers. Prüfen, ob die
Schlösser für das eigene Netzteil spezifiziert sind, und bei einem anderen Panel die Dokumentation des Verkäufers nutzen.

## Gemeinsame Schrankteile

Schlosspanel, Schlösser, Kabel, Aderendhülsen und Stecker sind die der
[gemeinsamen Komponenten](/de/dokumentation/hardware/#gemeinsame-komponenten). Die
[ESP32-spezifischen Komponenten](/de/dokumentation/hardware/#esp32-spezifische-komponenten)
nennen die Teile, die das Team aktuell bestellt, mit Beispiel-Links.

## Benötigtes Werkzeug

- Ein Laptop mit Python 3 und entweder ESP-IDF 6.1 oder Docker. Siehe
  [Toolchain einrichten](/de/dokumentation/esp32/flashing/#toolchain-einrichten).
- Ein Multimeter, um vor dem Einschalten Panelversorgung und Polarität zu prüfen.
- Ein kleiner Schraubendreher für die Klemmen.

## Weiter

[Teile verkabeln](/de/dokumentation/esp32/wiring/).
