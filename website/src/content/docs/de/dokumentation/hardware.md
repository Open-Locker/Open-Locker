---
title: Hardware (Stückliste)
description: Vorgeschlagene Stückliste für den Bau eines Open-Locker Testschranks.
sidebar:
  order: 5
---

Dieses Dokument beschreibt eine vorgeschlagene Stückliste für einen
Open-Locker-Testschrank.

Jeder Aufbau nutzt dieselbe Schlosshardware: ein oder mehrere
RS485-Schlosspanels, die die Schlösser ansteuern und ihre Türrückmeldung lesen. Nur der
Controller unterscheidet sich. Der Raspberry-Pi-Controller ist empfohlen.
Das RS485-Schlosspanel ist damit noch nicht auf Hardware validiert. Der
ESP32-Controller ist Bench-Firmware und noch nicht für Schränke im Einsatz.

## Geltungsbereich

Diese Stückliste konzentriert sich auf:

- Controller- und Kommunikationshardware
- Schlosspanel und Schlösser
- Verkabelung, Steckverbinder und Stromverteilung
- optionale Teile, die den Aufbau und die Erweiterung vereinfachen

Diese Stückliste deckt bewusst keine schrankabhängige mechanische Integration
ab, zum Beispiel:

- wie Schlösser in einen Holzschrank eingebaut werden
- wie Schlösser in einen Metallschrank eingebaut werden
- Bohrungen, Halterungen, Blechbearbeitung oder Verstärkungen

Diese Details hängen stark vom jeweiligen Schranktyp ab und sollten separat
dokumentiert werden, sobald es ein wiederholbares Schrankdesign gibt.

## Allgemeine Hinweise

- Die Lieferantenlinks sind nur Beispiele. Gleichwertige Teile anderer Anbieter
  sind in Ordnung, sofern ein Teil nicht ausdrücklich als erforderlich markiert
  ist.
- Wir haben derzeit keine Affiliate-Beziehungen zu den in diesem Dokument
  genannten Anbietern.
- Für die Beschaffung verwenden wir möglichst neutrale technische
  Bezeichnungen. Marketplace-Titel enthalten oft Marketing-Sprache, die für
  eine Dokumentation nicht hilfreich ist.
- Das Schlosspanel muss das Protokoll sprechen, das die Software umsetzt. Nur
  das unten genannte `SY-800R` wurde getestet; andere Panels können abweichen.
  Siehe
  [`docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md`](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0071-rs485-lock-panel-replies-with-active-feedback.md)
  und
  [`docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md`](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md).
- Das Waveshare-Board `Modbus RTU Relay (D)` wird nicht mehr unterstützt.
  Nur das Legacy-Client-Image `client-v1.0.0-beta.1` steuert es.
  Frühere Versionen dieser Stückliste haben es vorausgesetzt.
- Kabellängen hängen von Schrankgröße und Kabelführung ab.
- Die Dimensionierung des Netzteils hängt von der Anzahl der Fächer und
  Schlösser im fertigen Schrank ab.
- Diese Stückliste dokumentiert ein Beispiel dafür, wie das Projekt aufgebaut
  wurde. Sie ist keine Garantie für einen bestimmten Anbieter, eine Marke oder
  eine bestimmte Teile-Revision.

## Varianten

### Raspberry-Pi-Variante

Das ist die empfohlene Variante. Das RS485-Schlosspanel ist damit noch
nicht auf Hardware validiert. Der Pi führt das
Docker-Image des `locker-client` aus und spricht über einen USB-zu-RS485-Adapter
mit den Schlosspanels. Mehrere Panels können sich einen Bus teilen und
zusammen als eine große Schließfachbank arbeiten, jedes mit eigener DIP-Adresse. Der Client akzeptiert mehrere Adressen,
unterstützt aber ein Panel pro Bus, bis ein Abfragezyklus mit mehreren Panels
auf Hardware gemessen ist. Der
Abschnitt [Raspberry-Pi-Controller](/de/dokumentation/raspberry-pi/) beschreibt Verkabelung,
Installation und Inbetriebnahme.

### ESP32-Variante

Der ESP32 führt die `locker-firmware` aus und spricht über einen
TTL-zu-RS485-Wandler mit einem Schlosspanel. Das ist Bench-Firmware: Probiert
sie aus und helft, sie fertigzustellen, aber baut sie nicht in einen Schrank
ein, auf den sich Menschen verlassen. Stand und Grenzen stehen in der
[Dokumentation zum ESP32-Controller](/de/dokumentation/esp32/).

Ein Grund für diese Variante ist, dass die Raspberry-Pi-Variante in unseren
Tests nicht immer zuverlässig lief und gelegentlich ausgefallen ist.

## Gemeinsame Komponenten

Diese Teile gelten für beide Varianten.

| Komponente | Typische Menge | Hinweise | Beispiel-Link |
| --- | --- | --- | --- |
| RS485-Schlosspanel mit Türrückmeldung | 1 oder mehr, je nach Kanalzahl | Erforderliches Teil. Verwendet das `SY-800R`; nur dieses Panel-Modell wurde mit der Software getestet. Wählt eine Kanalvariante (`8CH`, `18CH`, `24CH` oder `50CH`): Das Angebot wählt sonst einen Wandler statt des Panels vor. Für mehr Fächer wählt eine größere Variante. Mehrere Panels können sich mit je eigener DIP-Adresse einen Bus teilen, aber der Client unterstützt ein Panel pro Bus, bis das auf Hardware gemessen ist. Die ESP32-Firmware steuert ein Panel pro Bus. | [SY-800R-Schlosspanel](https://de.aliexpress.com/item/1005004825186472.html) |
| 12-V-Schrankschloss mit Rückmeldekontakt | 1 pro Fach | Verwendet eine Schlossvariante mit integriertem Status- oder Erkennungskontakt: Wählt die Variante `4-wire`. Prüft, ob das Schloss für euer Netzteil spezifiziert ist. Die Montage hängt von Schrankmaterial und Türkonstruktion ab. | [12-V-Schloss, 4-Draht](https://de.aliexpress.com/item/1005009353572345.html), [Beispiel B](https://www.amazon.de/dp/B07B9WMKG2), [Beispiel C](https://www.amazon.de/dp/B071WBDFZR) |
| Schloss-Verlängerungskabel, SM-2,54-Stecker | 1 pro Schloss, optional | Verbindet ein Schloss ohne Schneiden oder Löten mit dem Panel. Wählt die Länge passend zum Schrank (0,5 m bis 5 m). | [Schloss-Verlängerungskabel](https://de.aliexpress.com/item/1005001952315573.html) |
| 12-V-DC-Netzteil | 1 pro Schrank | Dimensioniert das Netzteil für die maximale Anzahl gleichzeitig aktiver Schlösser plus Reserve für Controller und Panel. | [Beispiel-Netzteil](https://www.amazon.de/dp/B07GFFG1BQ) |
| Schrankinterne Leitung | nach Bedarf | Die Leitungslänge hängt von Schrankgeometrie und Kabelweg ab. | [Beispiel-Leitung](https://www.amazon.de/dp/B0BHSVC7HP) |
| Kabelkanal, selbstklebend | optional, empfohlen | Hält die Leitungen zu den Schlössern und zwischen den Panels ordentlich und schützt sie vor Türen und Böden. Wählt die Größe passend zur Kabelanzahl. | Kein fester Anbieter |
| RS485-Busleitung, verdrilltes Paar plus Masse | nach Bedarf | Verwendet ein verdrilltes Paar für A und B und eine weitere Ader für GND, zum Beispiel eine zweipaarige Leitung. Verbindet den Controller mit dem ersten Panel. | Kein fester Anbieter |
| Molex-Kabel, 6-polig, `39013063` | 1 pro weiterem Panel, optional | Verbindet Panels untereinander. Wählt `1xfemale to 1xmale` und die Länge. | [Molex-Kabel, 6-polig](https://de.aliexpress.com/item/1005006265790709.html) |
| Aderendhülsen, 0,34 mm2 | optional | Für saubere und zuverlässige Anschlüsse an Schraubklemmen. | [Beispiel-Aderendhülsen](https://www.amazon.de/dp/B0DJ759X65) |
| Einbau-DC-Hohlbuchse, 5,5 x 2,1 mm | 1 pro Schrank | Praktisch, um externe 12 V in das Schrankgehäuse zu führen. | [Beispiel-DC-Buchse](https://www.amazon.de/dp/B0F24DFZHF) |
| 4-poliges GX16-Steckverbinder-Set | optional | Praktisch, um mehrere Schränke elektrisch zu verbinden, zum Beispiel 12 V und den RS485-Bus. | [Beispiel-GX16-Steckverbinder](https://www.amazon.de/-/en/Aiqeer-Aviation-Thread-Connector-Female/dp/B09WXZNKXN/) |

## Raspberry-Pi-spezifische Komponenten

| Komponente | Typische Menge | Hinweise | Beispiel-Link |
| --- | --- | --- | --- |
| Raspberry Pi 4 oder 5 | 1 pro Schrank-Controller | Der aktuelle Aufbau verwendet einen Raspberry Pi 4 mit 4 GB RAM. | Kein fester Anbieter |
| USB-zu-RS485-Adapter | 1 | Verbindet den Raspberry Pi mit dem Bus der Schlosspanels. Konfiguriert ihn über seinen stabilen Pfad `/dev/serial/by-id/...`. | [Beispiel-USB-zu-RS485-Adapter](https://www.amazon.de/dp/B0B87D9LNC) |
| 12-V-zu-5-V-DC-DC-Wandler | 1 | Versorgt den Raspberry Pi aus der 12-V-Stromversorgung des Schranks. | [Beispiel-DC-DC-Wandler](https://www.amazon.de/dp/B09PFV3SWN) |

## ESP32-spezifische Komponenten

| Komponente | Typische Menge | Hinweise | Beispiel-Link |
| --- | --- | --- | --- |
| ESP32-S3-Entwicklungsboard | 1 pro Schrank-Controller | Der aktuelle Aufbau verwendet das Waveshare `ESP32-S3-DEV-KIT-N8R8` (ESP32-S3-WROOM-Modul, 8 MB Flash, 8 MB PSRAM). Die Firmware wurde zuerst auf einem klassischen ESP32 entwickelt. Bis die Portierung fertig ist ([#455](https://github.com/Open-Locker/Open-Locker/issues/455)), brauchen die dokumentierten Flash-Schritte einen klassischen ESP32 mit mindestens 4 MB Flash. Prüft vor dem Einsatz den [Stand der Portierung](/de/dokumentation/esp32-development/#auf-einen-anderen-chip-portieren). | [Waveshare-ESP32-S3-Dev-Kit](https://www.waveshare.com/esp32-s3-dev-kit-n8r8.htm) |
| TTL-zu-RS485-Wandler, 3,3 V, automatische Richtungsumschaltung | 1 | Verbindet den UART des ESP32 mit dem Panel-Bus. Er muss die Richtung automatisch umschalten, weil die Firmware keinen DE/RE-Pin ansteuert. Prüft das vor dem Kauf im Angebot. Versorgung über 3V3 des ESP32. | [TTL-zu-RS485-Wandler](https://www.amazon.de/dp/B0H2L2NRWJ) |
| 12-V-zu-5-V-DC-DC-Wandler mit USB-Ausgang | 1 | Versorgt das ESP32-Board per USB aus der 12-V-Stromversorgung des Schranks. Wählt 12 V Eingang und den USB-Stecker, der zum Board passt. | [DC-DC-Wandler, 5 V 3 A](https://de.aliexpress.com/item/1005007820939213.html) |
| Taster, Schließer | 1 | Von GPIO 4 nach GND. Der einzige Weg, einen Production-Build zurückzusetzen. | Kein fester Anbieter |
| USB-Datenkabel | 1 zum Flashen | Reine Ladekabel funktionieren nicht. | Kein fester Anbieter |

Anforderungen an den Chip und Alternativen stehen unter
[Chip wählen](/de/dokumentation/esp32/parts/#chip-wählen).

## 3D-gedruckte Teile

Optionale druckbare Teile liegen unter
[`hardware/models/`](https://github.com/Open-Locker/Open-Locker/tree/main/hardware/models):

- Gehäuse für den Controller (`OL Client housing base.3mf`,
  `OL Client housing cover.3mf`, `OL Client housing raspi holder .3mf`)
- eine Kappe (`cap.scad`) und ein PCB-Montageadapter (`pcb_mounting_adapter.scad`)

Für die Montage der Schlösser wählt ihr pro Aufbau eine der beiden Optionen:

- **Schlossgehäuse** (`OL Lock housing base.3mf`,
  `OL Lock housing cover left.3mf`, `OL Lock housing cover right.3mf`): sieht
  sauberer aus, braucht aber mehr Platz im Schrank.
- **Abstandhalter** für Schrankschlösser im FIT0620-Stil (`spacer1.scad`,
  `spacer2.scad`): parametrische OpenSCAD-Quellen, die sich leichter an den
  Schrank anpassen lassen.

Menge und Material hängen vom Schranklayout ab. Dieselbe Montage lässt sich
auch anders lösen, zum Beispiel mit zugeschnittenem Holz, Plattenmaterial oder
anderen selbst gebauten Halterungen.

## Nicht abgedeckte schrankabhängige Teile

Die folgenden Themen sind bewusst nicht Teil dieser Stückliste, weil sie vom
konkreten Schrank abhängen:

- Schloss-Halterungen und Montageplatten
- Bohrschablonen
- Türverstärkungen
- Montagematerial für Holzschränke
- Montagematerial für Metallschränke
- Gehäuseausschnitte und Nachbearbeitung

Diese Punkte sollten in einer schrank-spezifischen Aufbauanleitung dokumentiert
werden, sobald ein wiederholbares Schrankdesign existiert.

## Haftungsausschluss

Diese Stückliste dient als praktische Referenz für das Open-Locker-Projekt.
Teile und Lieferanten können sich im Laufe der Zeit ändern. Das Projekt
übernimmt keine Gewährleistung oder Lieferantenzusagen für die gelisteten
Teile.

## Feedback

Wenn ihr einen Open-Locker-Schrank auf Basis dieser Stückliste baut, freuen
wir uns über Feedback.

Hilfreiches Feedback wäre zum Beispiel:

- welche Teile gut funktioniert haben
- welche Teile schwer zu beschaffen waren
- kompatible Alternativteile oder andere Bezugsquellen
- schrankspezifische Erfahrungen aus dem Aufbau
- Korrekturen bei Mengen, elektrischen Werten oder Verdrahtungsannahmen

Rückmeldungen aus der Community helfen uns dabei, diese Stückliste zu
verbessern und künftige Builds leichter reproduzierbar zu machen.
