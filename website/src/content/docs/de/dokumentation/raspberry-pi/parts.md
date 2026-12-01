---
title: Teile
description: Was für einen Schließfachschrank mit Raspberry-Pi-Controller zu kaufen ist.
sidebar:
  order: 2
---

Das sind die Teile für einen Schrank mit einem RS485-Schlosspanel und bis zu 8 Fächern. Die
Händler-Links sind nur Beispiele, und mit keinem Händler besteht eine Affiliate-Beziehung.

## Controller-Teile

| Teil | Anzahl | Anforderung | Beispiel |
| --- | --- | --- | --- |
| Raspberry Pi | 1 | Ein Modell mit 64-Bit-Betriebssystem: Pi 3, 4, 5 oder Zero 2 W. Das Client-Image gibt es nur für `arm64`. Unser Aufbau nutzt einen Pi 4 mit 4 GB RAM; die anderen Modelle wurden nicht ausprobiert. Der Zero 2 W braucht außerdem einen Micro-USB-OTG-Adapter für den USB-A-Adapter unten | Kein fester Händler |
| microSD-Karte | 1 | Für Raspberry Pi OS Lite (64-bit). Keine Größe oder Marke wurde getestet | Kein fester Händler |
| USB-RS485-Adapter | 1 | Verbindet den Pi mit dem Panel. Der Client stellt 9600 Baud, 8N1 ein | [Waveshare USB to RS485](https://www.amazon.de/dp/B0B87D9LNC) |
| DC-DC-Wandler 12 V auf 5 V | 1 | Versorgt den Pi aus dem 12-V-Netzteil des Schranks. Prüfen, dass er den Strom liefert, den das Pi-Modell braucht; siehe [Stromversorgung](/de/dokumentation/raspberry-pi/wiring/#stromversorgung) | [Beispiel-Wandler](https://www.amazon.de/dp/B09PFV3SWN) |

## Schlosspanel und Schlösser

| Teil | Anzahl | Anforderung |
| --- | --- | --- |
| RS485-Schlosspanel | 1 pro Bus | 8 Kanäle, Adresse per DIP-Schalter, Türrückmeldung. Das Protokoll steht in [ADR-0071](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md). Der ESP32-Prüfaufbau nutzt ein SY-800R. Andere können abweichen. Unterstützt ist ein Panel pro Bus |
| Schloss mit Türrückmeldung | 1 pro Fach | Das Panel taktet den Freigabeimpuls; der Client sendet nur Kommandos |
| 12-V-Netzteil | 1 pro Schrank | Für die Schlösser auslegen, die gleichzeitig freigeben können, plus Panel und Pi |

Das Waveshare-Board `Modbus RTU Relay (D)` aus der
[Hardware-Liste](/de/dokumentation/hardware/#gemeinsame-komponenten) unterstützen aktuelle
Client-Images nicht. An seiner Stelle das Schlosspanel verwenden.

## Gemeinsame Schrankteile

Kabel, Aderendhülsen, DC-Buchse und GX16-Stecker sind die aus den
[gemeinsamen Komponenten](/de/dokumentation/hardware/#gemeinsame-komponenten). Die Connection
Boards dort wurden für das Waveshare-Relaisboard entworfen. Ob die 1N4007-Freilaufdioden aus dieser
Liste zu diesem Panel passen, ist nicht getestet.

## Werkzeug

- Ein Rechner mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/), um das
  Betriebssystem auf die Karte zu schreiben.
- Ein Multimeter, um 12 V, 5 V und die Polarität vor dem Einschalten zu prüfen.
- Ein kleiner Schraubendreher für die Klemmen.

## Weiter

[Die Teile verkabeln](/de/dokumentation/raspberry-pi/wiring/).
