---
title: Verkabelung
description: Raspberry Pi, USB-RS485-Adapter, Schlosspanel und Schlösser verbinden.
sidebar:
  order: 3
---

Am Ende dieser Seite erreicht der Pi das Schlosspanel über RS485 und bekommt seinen Strom aus dem
Netzteil des Schranks. Von diesem Aufbau gibt es noch keine Fotos, die Klemmenbezeichnungen also mit
der Dokumentation der eigenen Boards abgleichen.

## Schaltplan

```mermaid
flowchart LR
    pi[Raspberry Pi] -- USB --> adapter[USB-RS485-Adapter]
    adapter -- "A an A, B an B, GND an GND" --> panel[RS485-Schlosspanel<br/>DIP-Adresse, zum Beispiel 1]
    psu[12-V-Netzteil] -- "12 V" --> panel
    psu -- "12 V" --> dcdc[Wandler 12 V auf 5 V]
    dcdc -- "5 V" --> pi
    panel -- "ein Kanal pro Fach" --> lock[Schloss mit Türrückmeldung]
```

## Adapter an Schlosspanel

1. Den Adapter in einen USB-Anschluss des Pi stecken.
2. A des Adapters mit A des Panels verbinden, B mit B.
3. Haben beide eine GND-Klemme, diese verbinden.
4. Die DIP-Schalter des Panels auf eine Adresse von 1 bis 31 stellen und sie notieren. Sie kommt im
   Admin-Panel als **Slave-ID** hinein. Wie die Schalter einer Adresse entsprechen, steht in der
   Dokumentation des Händlers zum Panel.

Das Panel legt die seriellen Einstellungen auf 9600 Baud, 8N1 fest, und der Client nutzt sie. Am
Adapter ist nichts einzustellen. Terminierung und Biasing des Busses sind noch nicht getestet.

## Schlösser

An jeden genutzten Kanal ein Schloss anschließen. Notieren, welcher Kanal zu welchem Fach gehört:
Kanal 1 ist im Admin-Panel **Adresse** `0`, Kanal 2 ist `1` und so weiter.

## Stromversorgung

- **Panel und Schlösser:** das Panel an das 12-V-Netzteil anschließen. Bei einem anderen Panel die
  Spannung in der Dokumentation des Händlers prüfen.
- **Raspberry Pi:** der DC-DC-Wandler verbindet den Pi mit demselben 12-V-Netzteil. Nie 12 V direkt
  an den Pi legen. Ein Pi 4 braucht 5 V bei 3 A; für das eigene Modell die
  [Netzteil-Tabelle](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#power-supply)
  prüfen. Wie der Wandler an den Pi angeschlossen wird, ist für diesen Aufbau noch nicht dokumentiert.
- **Freilaufdioden:** die [Hardware-Liste](/de/dokumentation/hardware/#gemeinsame-komponenten)
  empfiehlt eine 1N4007 über jedem 12-V-Schloss. Ob dieses Panel sie braucht, ist nicht getestet.

## Vor dem Einschalten

- [ ] Das Netzteil misst 12 V, und das passt zu Panel und Schlössern.
- [ ] Der Ausgang des Wandlers misst 5 V. Vor dem Anschließen des Pi messen.
- [ ] A geht an A und B an B.
- [ ] Die DIP-Adresse des Panels ist notiert.
- [ ] Hinter keiner Tür kann etwas beschädigt werden, wenn ihr Schloss freigibt.

## Weiter

[Client installieren](/de/dokumentation/raspberry-pi/install/).
