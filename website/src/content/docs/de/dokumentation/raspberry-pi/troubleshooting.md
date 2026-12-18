---
title: Fehlerbehebung
description: Symptome, Ursachen und Lösungen für den Locker Client auf dem Raspberry Pi.
sidebar:
  order: 8
---

Das Beobachtete in den Tabellen unten suchen. Zitierter Text ist die genaue Meldung aus dem
Client-Log. Das Log zeigt dieser Befehl im Ordner `locker-client`:

```bash
docker compose logs -f locker-client
```

Ob der Container ständig neu startet, zeigt `docker compose ps`.

## Registrierung

| Beobachtung | Ursache | Lösung |
| --- | --- | --- |
| `PROVISIONING_TOKEN is required for first-time provisioning` | Der Client hat noch keinen Login, und `.env` enthält kein Token | `PROVISIONING_TOKEN` setzen, dann `docker compose up -d` |
| `Invalid or expired provisioning token.` | Das Token wurde benutzt, ersetzt oder ist älter als 24 Stunden | **Provisionierung neu starten** wählen, das neue Token in `.env` eintragen und den Client neu starten |
| `Provisioning timed out` | Die Verbindung zum Broker stand, aber das Backend antwortete nicht innerhalb von 30 Sekunden | `MQTT_BROKER_URL`, Bootstrap-Benutzer und -Passwort prüfen und ob der Pi den Broker erreicht |
| `Missing MQTT_DEFAULT_USERNAME or MQTT_DEFAULT_PASSWORD environment variables` | Der Bootstrap-Login fehlt in `.env` | Beide setzen, aus `MQTT_PROVISIONING_USERNAME` und `MQTT_PROVISIONING_PASSWORD` des Backends |
| Das Log zeigt einen Zertifikatsfehler | Das Zertifikat des Brokers stammt von keiner öffentlichen CA, oder sein Name passt nicht zur URL | Ein Zertifikat einer öffentlichen CA verwenden. Die Prüfung lässt sich nicht abschalten |

## Schlosspanel

| Beobachtung | Ursache | Lösung |
| --- | --- | --- |
| **Hardware** zeigt nicht erreichbar, und das Log zeigt `Board read failed, reporting its doors as unknown until it recovers` | Panel ohne Strom, falsche Verkabelung oder eine **Slave-ID**, die nicht der DIP-Adresse entspricht | Panelversorgung, A an A und B an B sowie die DIP-Adresse prüfen |
| `Serial reconnect gave up after final attempt` | Der Adapter ist 5-mal im Abstand von 5 Sekunden ausgefallen. Der Client wartet 60 Sekunden und versucht es dann erneut | Prüfen, ob der Adapter steckt. Nach dem Wiedereinstecken `docker compose up -d --force-recreate locker-client` ausführen. Ein Neustart behält das alte Gerät. Hat der Adapter unter `/dev` einen neuen Namen, zuerst `devices` in `docker-compose.yml` anpassen |
| Ein Kommando scheitert mit `RUNTIME_CONFIG_NOT_APPLIED` | Das Backend hat die Zuordnung noch nicht gesendet | Am Schrank **Konfiguration an Client senden** wählen |
| Ein Kommando scheitert mit `HARDWARE_ERROR` | Der serielle Port ließ sich nicht öffnen, die Entriegelung wurde also nicht gesendet. Oder die Antwort des Panels auf die Entriegelung ging verloren, und das Schloss hat sich vielleicht bewegt | Schloss ansehen, dann Adapter und Verkabelung prüfen. Der Client sendet diese Entriegelung nie von selbst erneut |
| Jeder Türzustand ist das Gegenteil der echten Tür | Falsche **Polarität der Schlossrückmeldung** | Sie ändern und **Konfiguration an Client senden** wählen |
| Die falsche Tür öffnet | **Adresse** oder **Slave-ID** des Fachs ist falsch. **Adresse** ist der Kanal minus 1 | Das Fach korrigieren und **Konfiguration an Client senden** wählen |

## Start

| Beobachtung | Ursache | Lösung |
| --- | --- | --- |
| `serial.port is required` | `config/locker-config.yml` enthält kein `serial.port` | Die Datei erneut aus `locker-config.yml.example` kopieren |
| `` locker-config.yml: `modbus:` is deprecated, rename it to `serial:` `` | Eine Datei aus einer älteren Version | Den Block umbenennen. Der Client funktioniert bis dahin weiter |
| `... is corrupt or incomplete: /data/...` | Eine Datei in `data/` ist beschädigt. Der Client ersetzt sie nicht | Den Client stoppen und die Datei aus der [Sicherung](/de/dokumentation/raspberry-pi/maintenance/#client-sichern) wiederherstellen. Sie nicht als schnelle Lösung löschen |
| `docker compose ps` zeigt den Client mit Exit-Code 75 im Neustart | Ein anderer Client nutzt denselben Ordner `data/` | Den anderen Client stoppen. Nie zwei Clients auf einem Ordner `data/` betreiben |
| `docker compose ps` zeigt Exit-Code 1 | Ein schwerer Fehler. Der Log-Eintrag `Fatal startup error` enthält die Ursache | Die Ursache auf dieser Seite suchen |

## Hilfe bekommen

Ein [Issue auf GitHub](https://github.com/Open-Locker/Open-Locker/issues) mit Image-Tag, den
Log-Zeilen um den Fehler und den eigenen Schritten öffnen. Vorher Tokens und Passwörter aus dem Log
entfernen.
