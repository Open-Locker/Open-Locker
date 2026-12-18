---
title: Warten und aktualisieren
description: Den Locker Client auf dem Raspberry Pi aktualisieren, sichern, neu registrieren und umziehen.
sidebar:
  order: 7
---

Jeden Befehl auf dieser Seite im Ordner `locker-client` auf dem Pi ausführen.

## Client aktualisieren

Mit `latest` aktualisiert Watchtower den Client selbst. Mit einem Release-Tag wie `client-v1.0.0-beta.2`:

1. Den neuen Tag als `LOCKER_CLIENT_IMAGE_TAG` in `.env` setzen.
2. Laden und neu starten:

   ```bash
   docker compose pull
   docker compose up -d
   ```

3. Prüfen, dass der Schrank im Admin-Panel wieder online zeigt.

Ein Stopp wartet bis zu 60 Sekunden, damit ein laufendes Öffnen fertig wird. Ihn nicht erzwingen.

## Client sichern

`config/`, `data/` und `.env` nach der Inbetriebnahme und nach jeder Änderung am Schrank an einen
sicheren Ort kopieren. `data/` enthält den MQTT-Login des Clients, seine Fachzuordnung und die
Aufzeichnung der bearbeiteten Kommandos. Die Sicherung so privat halten wie den Pi, denn der Login
öffnet diesen Schrank.

Dateien in `data/` nie als Routinelösung löschen. Der Client startet bei einer beschädigten Datei
absichtlich nicht: Nur diese Datei aus der Sicherung wiederherstellen.

Eine Sicherung ist älter als der laufende Ordner. Wird `.mqtt-dedup-state.json` aus ihr
wiederhergestellt, fehlt die Aufzeichnung aller seitdem bearbeiteten Kommandos, und ein Kommando, das
der Broker erneut zustellt, kann erneut laufen. Diese Datei nur wiederherstellen, wenn sie die beschädigte
ist, und den Schrank danach beobachten, bis er wieder normal läuft.

## Client auf einen neuen Pi oder eine neue Karte umziehen

1. Den alten Client mit `docker compose down` stoppen.
2. Den [Client installieren](/de/dokumentation/raspberry-pi/install/) auf dem neuen Pi, aber nicht
   starten.
3. `config/`, `data/` und `.env` vom gestoppten alten Pi, nicht aus einer älteren Sicherung, in den neuen Ordner `locker-client` kopieren.
   `data/` auf Modus `700` lassen.
4. Mit `docker compose up -d` starten. Er nutzt den gespeicherten Login und braucht kein neues Token.

## Client neu registrieren

Das ist nötig, wenn der Login verloren ist oder für den Schrank **Provisionierung neu starten**
gewählt wurde. Der alte Login hört in diesem Moment auf zu funktionieren.

1. Am Schrank im Admin-Panel **Provisionierung neu starten** wählen und das neue Token kopieren.
2. Den Client mit `docker compose down` stoppen.
3. Den alten Login zur Seite legen. Ihn behalten, bis die neue Registrierung funktioniert:

   ```bash
   mv data/.mqtt-credentials.json data/.mqtt-credentials.json.old
   ```

4. Das neue Token als `PROVISIONING_TOKEN` in `.env` setzen.
5. Den Client mit `docker compose up -d` starten und
   [das Ergebnis prüfen](/de/dokumentation/raspberry-pi/commissioning/#ergebnis-prüfen).

## Panel oder Fächer ändern

Die Fächer des Schranks im Admin-Panel bearbeiten und **Konfiguration an Client senden** wählen. Die
Zuordnung liegt im Backend, auf dem Pi ist also nichts zu ändern. Bei einem anderen Adapter die
`devices`-Zeile in `docker-compose.yml` anpassen und `docker compose up -d` ausführen.

## Den Schrank an einen ESP32 übergeben

1. Den Client mit `docker compose down` stoppen, dann das RS485-Adernpaar vom Panel trennen.
2. Den [ESP32 in Betrieb nehmen](/de/dokumentation/esp32/commissioning/), mit einem neuen Token.
   **Provisionierung neu starten** beendet den Login des Pi.

Nie beide Controller an einem Panel angeschlossen lassen.
