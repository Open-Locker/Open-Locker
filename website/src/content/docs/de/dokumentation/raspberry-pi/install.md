---
title: Client installieren
description: Raspberry Pi OS vorbereiten, Docker installieren und die Dateien des Locker Clients einrichten.
sidebar:
  order: 4
---

Am Ende dieser Seite hat der Pi Docker und einen Ordner `locker-client`, der auf den
USB-RS485-Adapter zeigt. Gestartet wird der Client auf der
[nächsten Seite](/de/dokumentation/raspberry-pi/commissioning/), weil er ein Token braucht, das nur
24 Stunden gilt.

## Betriebssystem vorbereiten

1. **Raspberry Pi OS Lite (64-bit)** mit dem
   [Raspberry Pi Imager](https://www.raspberrypi.com/software/) auf die Karte schreiben. Ein
   32-Bit-System funktioniert nicht, weil kein 32-Bit-ARM-Client-Image veröffentlicht wird.
2. In den Einstellungen des Imagers einen Benutzer anlegen, SSH einschalten und, ohne Ethernet, das
   WLAN eintragen.
3. Den Pi starten und sich per SSH verbinden.
4. Das System aktualisieren:

   ```bash
   sudo apt update && sudo apt full-upgrade -y
   ```

## Docker installieren

1. Docker Engine und das Compose-Plugin wie für
   [Debian in der Docker-Dokumentation](https://docs.docker.com/engine/install/debian/) beschrieben
   installieren. Docker verweist 64-Bit-Raspberry-Pi-OS auf diese Anleitung.
2. Dem eigenen Benutzer Docker erlauben, dann ab- und wieder anmelden:

   ```bash
   sudo usermod -aG docker $USER
   ```

3. Prüfen:

   ```bash
   docker compose version
   docker info
   ```

   Es sollte die Compose-Version erscheinen, dann die Angaben zum Daemon ohne Berechtigungsfehler.

## Client-Dateien holen

```bash
sudo apt install -y git
git clone --depth 1 https://github.com/Open-Locker/Open-Locker.git
cd Open-Locker/locker-client
cp .env.example .env
chmod 600 .env
mkdir -p config data
chmod 700 data
cp locker-config.yml.example config/locker-config.yml
```

`.env` und `data/` privat halten. In `.env` stehen später das Token und das Bootstrap-Passwort, in `data/` der MQTT-Login des Clients. Nie `chmod 777` darauf
anwenden.

## Client auf den Adapter einstellen

1. Den Adapter einstecken und die seriellen Geräte auflisten:

   ```bash
   ls -l /dev/serial/by-id/
   ```

   Es sollte ein Eintrag für den Adapter erscheinen, zum Beispiel
   `usb-FTDI_USB_RS485-if00-port0 -> ../../ttyUSB0`. Diesen Pfad verwenden, nicht `/dev/ttyUSB0`,
   weil sich `ttyUSB0` nach einem Neustart ändern kann.

2. In `docker-compose.yml` die linke Seite der `devices`-Zeile auf den eigenen Pfad ändern:

   ```yaml
   devices:
     - /dev/serial/by-id/usb-FTDI_USB_RS485-if00-port0:/dev/ttyACM0
   ```

   Die rechte Seite ist der Pfad im Container. `config/locker-config.yml` nutzt ihn bereits als
   `serial.port`, dort ist also nichts zu ändern.

## Image wählen

`LOCKER_CLIENT_IMAGE_TAG` in `.env` setzen:

- `latest` folgt `main`. Der Watchtower-Container aus der Compose-Datei prüft alle 5 Minuten auf ein
  neues `latest` und aktualisiert den Client ohne Rückfrage.
- Ein Release-Tag wie `client-v1.0.0-beta.2` legt ein Release fest. Für einen Beta- oder
  Produktionsschrank einen solchen Tag verwenden. Die Tags stehen auf der
  [Paketseite](https://github.com/orgs/Open-Locker/packages/container/package/locker-client).
- Ein `sha-<commit>`-Tag folgt einem Commit. Ein Release-Build dieses Commits veröffentlicht den Tag
  erneut, sein Image kann sich also ändern, und Watchtower aktualisiert dann den Client.

`client-v1.0.0-beta.1` nicht mit dem Schlosspanel verwenden. Dieses Release steuert nur das
Waveshare-Relaisboard.

## Dateien prüfen

```bash
docker compose config
```

Es sollte die vollständige Konfiguration mit dem eigenen Gerätepfad erscheinen, ohne Fehler. Den
Client noch nicht starten.

## Weiter

[Client in Betrieb nehmen](/de/dokumentation/raspberry-pi/commissioning/).
