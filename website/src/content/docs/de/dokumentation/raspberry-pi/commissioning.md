---
title: Inbetriebnahme
description: Den Raspberry-Pi-Client beim Backend registrieren und ihm die Fachzuordnung senden.
sidebar:
  order: 5
---

Bei der Inbetriebnahme bekommt der Client die Broker-Adresse und ein einmaliges Token. Danach
registriert er sich, speichert seinen eigenen MQTT-Login, und der Schrank erscheint im Admin-Panel als
online. Anschließend die Fachzuordnung aus dem Admin-Panel an den Client senden.

## Vorbereitung

- Die Client-Dateien aus [Client installieren](/de/dokumentation/raspberry-pi/install/).
- Ein Admin-Konto im Backend mit der Berechtigung `lockerbank.configure`.
- Von der Administration des Backends:
  - Die Broker-URL, zum Beispiel `mqtts://mqtt.example.com:8883`. Das Zertifikat muss von einer
    öffentlichen CA stammen. Der Client läuft in seinem eigenen Container, eine auf dem Pi installierte CA
    zählt also nicht, und eine private CA wird nicht unterstützt. Die Zertifikatsprüfung lässt sich nicht
    abschalten.
  - Bootstrap-Benutzer und -Passwort: `MQTT_PROVISIONING_USERNAME` und `MQTT_PROVISIONING_PASSWORD`
    des Backends.

## Admin-Panel vorbereiten

Von diesen Schritten gibt es noch keine Screenshots. Die Bezeichnungen stammen aus dem Quellcode des
Panels.

1. Unter **Schließfachschränke** einen Schrank anlegen. Ein neuer Schrank nutzt das
   RS485-Schlosspanel. **Polarität der Schlossrückmeldung** passend zu den Schlössern setzen. Ist sie unbekannt, **Aktives Signal bedeutet: Tür schließt** wählen und ändern, wenn der
   [Türzustand umgekehrt ist](/de/dokumentation/raspberry-pi/verify/#türereignisse-erreichen-die-app).
2. Die Fächer hinzufügen. Für jedes **Nummer**, **Slave-ID** (die DIP-Adresse des Panels) und
   **Adresse** (der Kanal minus 1, Kanal 1 ist also `0`) setzen.
3. **Bereitstellungstoken ausstellen** wählen und mit **Token ausstellen** bestätigen.
4. Das Token aus dem Dialog kopieren. Es gilt **24 Stunden**, funktioniert **einmal** und wird nicht
   erneut angezeigt. Ist es verloren, liefert **Provisionierung neu starten** ein neues.

## Client starten

1. In `locker-client/.env` auf dem Pi diese Werte setzen:

   ```bash
   PROVISIONING_TOKEN=<das Token aus dem Dialog>
   MQTT_BROKER_URL=mqtts://mqtt.example.com:8883
   MQTT_DEFAULT_USERNAME=<MQTT_PROVISIONING_USERNAME des Backends>
   MQTT_DEFAULT_PASSWORD=<MQTT_PROVISIONING_PASSWORD des Backends>
   ```

2. Den Client starten und sein Log verfolgen:

   ```bash
   docker compose up -d
   docker compose logs -f locker-client
   ```

3. Nach der Verbindung zum Broker wartet der Client bis zu 30 Sekunden auf die Antwort des Backends. Schlägt die
   Registrierung fehl, zeigt das Log
   `Fatal startup error`, und der Container startet neu. Siehe
   [Fehlerbehebung](/de/dokumentation/raspberry-pi/troubleshooting/#registrierung).
4. Wenn der Schrank im Admin-Panel online ist, am Schrank **Konfiguration an Client senden** wählen.
   Nur damit bekommt der Client die Fachzuordnung.

Der Client liest das Token nur, solange er keinen eigenen Login in `data/` hat. Danach wird das Token
in `.env` nicht mehr genutzt.

## Ergebnis prüfen

Am Schrank im Admin-Panel:

- **Status des Bereitstellungstokens** zeigt **Verbraucht**, und **Bereitgestellt am** hat eine Zeit.
- **Status** in der Liste zeigt online.
- **Konfigurationsstatus** zeigt **Sauber (vom Client bestätigt)**: Der Client hat die Zuordnung
  bestätigt. Zeigt er **Ausstehend (noch nicht vom Client bestätigt)**, **Konfiguration an Client
  senden** erneut wählen.

Danach [den Schrank End-to-End prüfen](/de/dokumentation/raspberry-pi/verify/).

## Inbetriebnahme-Protokoll

Ein Protokoll pro Schrank führen. Das Token nie hier eintragen.

| Feld | Wert |
| --- | --- |
| Schließfachschrank | |
| Hostname des Pi | |
| Adapterpfad in `/dev/serial/by-id/` | |
| DIP-Adresse des Panels | |
| Image-Tag | |
| Datum | |
| Bearbeitet von | |

## Weiter

[End-to-End prüfen](/de/dokumentation/raspberry-pi/verify/).
