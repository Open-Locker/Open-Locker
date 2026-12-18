---
title: Raspberry-Pi-Controller
description: Was der Locker Client auf dem Raspberry Pi macht, wie ausgereift er ist und der Weg durch diese Seiten.
sidebar:
  order: 1
  label: Überblick
---

Ein Raspberry Pi am Schrank führt den Locker Client in Docker aus. Er nimmt Kommandos vom Backend
über MQTT entgegen und steuert ein RS485-Schlosspanel über einen USB-RS485-Adapter. Den Vergleich
mit dem ESP32 zeigt [Controller wählen](/de/dokumentation/esp32/).

:::caution[Das RS485-Schlosspanel ist noch nicht auf Hardware validiert]
Der Client steuert nur das RS485-Schlosspanel. Der frühere, validierte Aufbau nutzte ein
Waveshare-Relaisboard, das der Client nicht mehr unterstützt
([ADR-0089](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md)).
Die Prüfungen auf echter Hardware für das Panel, etwa Entriegelungszeit, Verkabelung, Schutz und
ein Dauertest, stehen noch aus. Einen neuen Aufbau beaufsichtigen, bis sie bestanden sind.
:::

## Was der Client macht

1. Er registriert sich einmal mit einem einmaligen Token aus dem Admin-Panel und speichert seinen
   eigenen MQTT-Login.
2. Er bekommt die Fachzuordnung vom Backend und speichert sie.
3. Bei einem Öffnen-Kommando sendet er eine Entriegelung an das Panel. Von selbst sendet er sie nie
   ein zweites Mal.
4. Er liest die Türen, meldet ihren Zustand und sendet einen Heartbeat.

Der Client spricht denselben
[MQTT-Vertrag](https://github.com/Open-Locker/Open-Locker/tree/main/docs/asyncapi) wie die
ESP32-Firmware. Ein Schrank wird von einem Controller gesteuert, nie von beiden.

## Image-Versionen

| Image-Tag | Schlosshardware | Verwenden? |
| --- | --- | --- |
| `client-v1.0.0-beta.1` | Nur Waveshare-Relaisboard | Nur für einen bestehenden Waveshare-Schrank |
| `client-v1.0.0-beta.2` | RS485-Schlosspanel | Ja, für einen Beta- oder Produktionsschrank |
| `latest` | RS485-Schlosspanel | Zum Testen. Folgt `main` |
| `sha-<commit>` | Der Stand dieses `main`-Commits | Nur, um einen Commit zu testen. Ein Release-Build kann ihn erneut veröffentlichen |

## Der Weg durch diese Seiten

1. [Teile](/de/dokumentation/raspberry-pi/parts/): was zu besorgen ist.
2. [Verkabelung](/de/dokumentation/raspberry-pi/wiring/): Pi, Adapter, Panel und Schlösser verbinden.
3. [Client installieren](/de/dokumentation/raspberry-pi/install/): Betriebssystem, Docker und die Client-Dateien.
4. [Inbetriebnahme](/de/dokumentation/raspberry-pi/commissioning/): den Client beim Backend registrieren.
5. [End-to-End prüfen](/de/dokumentation/raspberry-pi/verify/): ein Fach aus Admin-Panel und App öffnen.

Läuft der Client, helfen [Warten und aktualisieren](/de/dokumentation/raspberry-pi/maintenance/),
[Fehlerbehebung](/de/dokumentation/raspberry-pi/troubleshooting/) und die
[Referenz](/de/dokumentation/raspberry-pi/reference/). Für die Arbeit am Client-Code beginnt
[Loslegen](/de/dokumentation/getting-started/#locker-client).
