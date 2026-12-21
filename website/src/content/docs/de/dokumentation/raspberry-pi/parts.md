---
title: Teile
description: Was für einen Schließfachschrank mit Raspberry-Pi-Controller zu kaufen ist.
sidebar:
  order: 2
---

Das sind die Teile für einen Schrank mit einem RS485-Schlosspanel. Die vollständige Liste, auch
mit größeren Panels, steht in der [Hardware-Liste](/de/dokumentation/hardware/). Die
Händler-Links sind nur Beispiele, und mit keinem Händler besteht eine Affiliate-Beziehung.

## Controller-Teile

| Teil | Anzahl | Anforderung | Beispiel |
| --- | --- | --- | --- |
| Raspberry Pi | 1 | Pi 4 mit 4 GB RAM: unser Aufbau nutzt ihn. Ein Pi 3 oder Pi 5 sollte funktionieren, weil beide ein 64-Bit-Betriebssystem ausführen und es das Client-Image für `arm64` gibt, sie wurden aber nicht ausprobiert | Kein fester Händler |
| microSD-Karte | 1 | Für Raspberry Pi OS Lite (64-bit). Keine Größe oder Marke wurde getestet | Kein fester Händler |
| USB-RS485-Adapter | 1 | Verbindet den Pi mit dem Panel. Der Client stellt 9600 Baud, 8N1 ein | [Waveshare USB to RS485](https://www.amazon.de/dp/B0B87D9LNC) |
| DC-DC-Wandler 12 V auf 5 V | 1 | Versorgt den Pi aus dem 12-V-Netzteil des Schranks. Prüfen, dass er den Strom liefert, den das Pi-Modell braucht; siehe [Stromversorgung](/de/dokumentation/raspberry-pi/wiring/#stromversorgung) | [Beispiel-Wandler](https://www.amazon.de/dp/B09PFV3SWN) |

## Schlosspanel und Schlösser

| Teil | Anzahl | Anforderung |
| --- | --- | --- |
| RS485-Schlosspanel | 1 oder mehr | SY-800R mit 8, 18, 24 oder 50 Kanälen, Adresse per DIP-Schalter, Türrückmeldung. Das Protokoll steht in [ADR-0071](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md). Andere Panels können abweichen. Unterstützt ist ein Panel pro Bus. Der Client akzeptiert mehrere DIP-Adressen, aber mehrere Panels an einem Bus sind noch nicht auf Hardware gemessen |
| Schloss mit Türrückmeldung | 1 pro Fach | Das Panel taktet den Freigabeimpuls; der Client sendet nur Kommandos |
| 12-V-Netzteil | 1 pro Schrank | Für die Schlösser auslegen, die gleichzeitig freigeben können, plus Panel und Pi |

Aktuelle Client-Images unterstützen das Waveshare-Board `Modbus RTU Relay (D)` nicht. An seiner
Stelle das Schlosspanel verwenden.

## Gemeinsame Schrankteile

Kabel, Kabelkanal, Aderendhülsen, DC-Buchse und GX16-Stecker sind die aus den
[gemeinsamen Komponenten](/de/dokumentation/hardware/#gemeinsame-komponenten).

## Werkzeug

- Ein Rechner mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/), um das
  Betriebssystem auf die Karte zu schreiben.
- Ein Multimeter, um 12 V, 5 V und die Polarität vor dem Einschalten zu prüfen.
- Ein kleiner Schraubendreher für die Klemmen.

## Weiter

[Die Teile verkabeln](/de/dokumentation/raspberry-pi/wiring/).
