---
title: Betrieb
description: Produktions-Deployment des Backends, mehrere Organisationen, Locker Client am Standort, Monitoring und Hosting-Optionen.
sidebar:
  order: 4
---

## Cloud-Backend deployen

Das Backend läuft als Docker-Compose-Stack auf einem zentralen Server (VPS
oder Cloud-Instanz). Ein eigenständiges Deployment ergänzt den gepflegten
Traefik-Edge:

```bash
cd locker-backend
docker compose \
  -f docker-compose.prod.yml \
  -f docker-compose.prod.traefik.yml \
  up -d
```

Zuvor `APP_DOMAIN`, `REVERB_DOMAIN`, `MQTT_DOMAIN` und `ACME_EMAIL` setzen.
Öffentlich erreichbar sind HTTPS auf Port 443 und MQTTS auf Port 8883.
Mosquitto-Port 1883 bleibt unverschlüsselt im Docker-Netz und wird in
Produktion nicht veröffentlicht.

Für Coolify v4 das Git-basierte **Docker Compose** Build Pack verwenden und
**Docker Compose Location** auf
`/locker-backend/docker-compose.prod.coolify.yml` setzen. Die Datei enthält
den Produktions-Stack inline, weil Coolify Compose `extends` und `include`
nicht auflöst. Coolifys ähnlich benanntes Custom Compose Override
konfiguriert die Coolify-Infrastruktur und ist kein Anwendungs-Overlay.
Der verwaltete Traefik-Proxy **muss** einen TCP-Entrypoint `mqtts` auf
Port 8883 veröffentlichen. Coolify legt den Entrypoint nicht aus dem
App-Compose an. Unter **Servers → dein Server → Proxy → Configuration**
die bestehenden HTTP/HTTPS-Einträge behalten und Folgendes **dazumergen**,
danach den **Proxy neu starten**:

```yaml
ports:
  - "8883:8883"

command:
  - "--entrypoints.mqtts.address=:8883"
```

Kein `1883:1883` in der Coolify-Port-UI. Setzt Coolify die Proxy-Config
zurück, den Schritt wiederholen. Der Adapter routet
HostSNI(*) über diesen Entrypoint zu Mosquitto-Port 1883.
Coolify interpoliert `${VAR}` in Compose-Labels nicht.

Die vollständigen Anleitungen für Standalone und Coolify einschließlich
Firewall, DNS, Zertifikaten und Smoke Tests stehen im
[Installationsleitfaden](https://github.com/Open-Locker/Open-Locker/blob/main/docs/Installation.md).

### Image-Version pinnen

Für Beta- und Produktions-Deployments das Image in `locker-backend/.env` auf
einen unveränderlichen Release-Tag pinnen; `latest` nicht deployen:

```bash
BACKEND_IMAGE_TAG=backend-v1.0.0-beta.1
```

```bash
docker compose \
  -f docker-compose.prod.yml \
  -f docker-compose.prod.traefik.yml \
  pull
docker compose \
  -f docker-compose.prod.yml \
  -f docker-compose.prod.traefik.yml \
  up -d --force-recreate
```

Die laufende Version ist über `GET /api/identify` als `version` abfragbar.

### MQTT-Authentifizierung

Der Mosquitto-Broker authentifiziert Clients gegen die Laravel-API
(`mosquitto-go-auth`). Die Konfiguration wird aus dem Template erzeugt:

```bash
just setup-mqtt
```

Ohne `just`: `mosquitto.conf` aus dem Beispiel kopieren und in den
Webhook-URIs `mosq_secret=<MOSQ_HTTP_PASS>` eintragen, dann den
Mosquitto-Container neu starten.

Locker Clients verwenden `mqtts://<mqtt-domain>:8883` und prüfen öffentliches
Zertifikat und Hostnamen. Vor der Abnahme einen authentifizierten MQTT-Roundtrip
über Port 8883 testen und bestätigen, dass Port 1883 von außerhalb des
Docker-Hosts nicht erreichbar ist.

Auf allen Backend-Instanzen muss derselbe gültige Laravel-`APP_KEY` gesetzt
sein. Das Backend leitet daraus einen domain-separierten HMAC-Subkey für
Provisionierungs-Tokens ab; ein zusätzliches Provisionierungsgeheimnis ist
nicht erforderlich. Eine `APP_KEY`-Rotation invalidiert offene, noch nicht
verbrauchte Provisionierungs-Tokens, für die anschließend neue Tokens
ausgestellt werden müssen. Bereits provisionierte Geräte verwenden ihre
MQTT-Zugangsdaten weiter.

### Admin-Benutzer anlegen

Vor dem ersten Deployment `ADMIN_EMAIL` setzen oder ausführen:

```bash
docker compose exec app php artisan first-admin:create admin@example.com
```

Der Mailversand muss funktionieren, damit der Admin ein Passwort setzen kann.
Das Admin-Panel ist unter `https://<deine-domain>/admin` erreichbar.

## Mehrere Organisationen

Eine Installation kann mehrere Organisationen bedienen, zum Beispiel eine
Bibliothek und einen Sportverein. Jede Organisation hat eigene
Schließfachschränke, Fächer, Gruppen, Zugänge und Mitglieder. Ihre Manager und
Admins sehen die anderen Organisationen nicht.

Jede Installation beginnt mit einer Organisation namens „Default organization“.
Ihr gehören alle vorhandenen Daten.

### Entscheiden, ob der Mehr-Organisationen-Modus nötig ist

- **Modus ausgeschaltet lassen**, wenn ein Betreiber alles verwaltet, auch bei
  mehreren Standorten. Standorte über Schließfachschränke und Gruppen trennen.
- **Modus einschalten**, wenn unabhängige Gruppen ihre eigenen Schließfächer
  verwalten und die Benutzer der anderen nicht sehen dürfen.

Alle Organisationen teilen sich:

- Die Nutzungsbedingungen und die Datenschutzerklärung. Nur ein
  Plattform-Administrator bearbeitet sie, und eine neue Version gilt für alle.
- Das zentrale Audit-Protokoll. Es zeigt die Ereignisse aller Organisationen, und
  nur ein Plattform-Administrator sieht es.
- Die Benutzerkonten. Eine Person hat ein Konto und ein Passwort und kann Mitglied
  mehrerer Organisationen sein.
- Die Adresse von App und Admin-Panel, die Mail-Einstellungen und den MQTT-Broker.

### Organisation anlegen

:::caution[Die zweite Organisation lässt sich nicht rückgängig machen]
Der Modus lässt sich nur ausschalten, solange eine einzige Organisation existiert.
Kein Befehl und keine Seite löscht eine Organisation oder benennt sie um. Ein
Schließfachschrank kann nicht in eine andere Organisation umziehen. Der einzige Weg
zurück ist, [ein Backup wiederherzustellen](#backup-wiederherstellen). Dabei gehen
alle Änderungen verloren, die neuer sind als das Backup.
:::

Die Befehle auf dem Server in `locker-backend/` ausführen. Sie gelten für das
eigenständige Deployment. In Coolify zuerst ein Datenbank-Backup erstellen, dessen
Wiederherstellung bekannt ist; dafür enthält diese Anleitung kein getestetes
Coolify-Verfahren. Danach die Variable in der Ressource setzen, neu deployen und den
`php artisan`-Befehl in einem Terminal des `app`-Containers ausführen.

Das Backend-Release muss den Befehl enthalten. Zur Prüfung: Die Liste muss
`organizations:create` enthalten.

```bash
docker compose -f docker-compose.prod.yml exec app php artisan list organizations
```

1. Ein Datenbank-Backup erstellen und prüfen, dass es lesbar ist. Die Datei enthält
   personenbezogene Daten: vertraulich behandeln und auf einen anderen Rechner
   kopieren.

   ```bash
   docker compose -f docker-compose.prod.yml exec -T db \
     sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' \
     > before-multi-organization.dump
   docker compose -f docker-compose.prod.yml exec -T db \
     pg_restore --list < before-multi-organization.dump
   ```

   Der zweite Befehl gibt eine Liste von Tabellen aus.

2. Den Modus in `locker-backend/.env` setzen:

   ```bash
   MULTI_ORGANIZATION=true
   ```

3. Die Container neu erstellen. Ein Neustart behält den alten Wert.

   ```bash
   docker compose \
     -f docker-compose.prod.yml \
     -f docker-compose.prod.traefik.yml \
     up -d --force-recreate
   ```

4. Im Admin-Panel **Benutzer** öffnen und die Person anlegen, die Admin der neuen
   Organisation wird. Hat die Person schon ein Konto, diesen Schritt überspringen.
   Eine neue Person erhält eine E-Mail, um ein Passwort zu setzen.

5. Die Organisation anlegen. Name, Slug und E-Mail ersetzen. Der Slug ist der Teil
   der URL, der die Organisation benennt.

   ```bash
   docker compose -f docker-compose.prod.yml exec app \
     php artisan organizations:create "Sportverein" \
     --slug=sportverein --admin=sina@example.com
   ```

   Die Ausgabe ist:
   `Created organization "Sportverein" (sportverein) with admin sina@example.com.`

6. Die neue Person aus Schritt 4 ist auch Mitglied der Organisation, in der das
   Konto angelegt wurde. Gehört sie dort nicht hin, sie in dieser Organisation
   öffnen und **Aus Organisation entfernen** wählen.

Zur Kontrolle meldet sich der neue Admin unter
`https://<deine-domain>/admin/sportverein` an. Das Menü zeigt **Fächer**,
**Benutzer**, **Gruppen** und **Schließfachschränke**, und die Listen enthalten
nichts aus anderen Organisationen.

Ein Plattform-Administrator wechselt die Organisation im Menü oben in der
Seitenleiste. Neue Benutzer, Gruppen und Schließfachschränke gehören zu der
Organisation, die gerade geöffnet ist.

Wenn der Befehl oder der Start fehlschlägt:

| Meldung | Ursache und Lösung |
| --- | --- |
| `Multi-organization mode is off.` | Der Container hat den alten Wert. Schritte 2 und 3 wiederholen |
| `Give --admin with the email of an existing user.` | Das Konto existiert nicht. Zuerst Schritt 4 ausführen |
| `The slug "…" is already used.` | Eine andere Organisation hat diesen Slug. Einen anderen wählen |
| `The slug "…" is the name of an admin panel page.` | Der Slug ist reserviert, zum Beispiel `login`. Einen anderen wählen |
| `Open-Locker does not start: the database has 2 organizations, but multi-organization mode is off.` | `MULTI_ORGANIZATION=true` setzen und Schritt 3 wiederholen |

### URLs des Admin-Panels

Die URL jeder Seite im Admin-Panel enthält den Slug der Organisation, auch bei nur
einer Organisation: `/admin/default/users`. Die Anmeldeseite bleibt unter
`/admin/login`. Nach der Anmeldung öffnet `/admin` die Standard-Organisation oder,
wenn man diese nicht verwaltet, die erste eigene Organisation.

Alte Lesezeichen ohne Slug, etwa `/admin/users`, öffnen die Seite in der
Standard-Organisation. Wer diese nicht verwaltet, erhält eine 404-Seite und braucht
die neue URL. Den Namen einer Seite, etwa `users`, nicht als Slug verwenden: Das
alte Lesezeichen öffnet dann stattdessen diese Organisation.

### Wer was darf

Eine Person hat in jeder Organisation eine Rolle: Mitglied, Manager oder
Organisations-Admin. „Plattform-Administrator“ ist eine Rolle für die ganze
Installation.

| | Mitglied | Manager | Organisations-Admin | Plattform-Administrator |
| --- | --- | --- | --- | --- |
| Arbeitet im Admin-Panel | nein | Organisationen mit dieser Rolle | Organisationen mit dieser Rolle | alle Organisationen |
| Sieht Fächer in der App | mit eigenem Zugang | mit eigenem Zugang | alle der Organisation | alle |
| Öffnet jedes Fach im Admin-Panel und sieht dessen Verlauf | nein | ja | ja | ja |
| Verwaltet Benutzer, Gruppen und Zugänge | nein | ja ¹ | ja ¹ | ja |
| Legt Schließfachschränke an und richtet sie ein | nein | nein | ja | ja |
| Erhält Hilfeanfragen und Warnungen zu Schließfächern per E-Mail | nein | ja | ja | nur als Mitglied der Organisation |
| Entfernt Personen aus der Organisation, Modus an | nein | nur Mitglieder | alle außer Organisations-Admins | alle |
| Löscht Konten, Modus an | nein | nein | nein | ja ² |
| Löscht Konten, Modus aus | nein | ja, aber keine Admins | ja, aber keine Admins | ja ² |
| Gibt und entzieht Rollen | nein | nein | nein | ja ² |
| Nutzungsbedingungen, Datenschutzerklärung, zentrales Audit-Protokoll | nein | nein | nein | ja |

¹ Mit diesen Grenzen:

- Manager und Organisations-Admins ändern Name oder E-Mail einer Person oder senden
  einen Passwort-Reset nur, wenn sie in jeder Organisation dieser Person Manager oder
  Admin sind. Bei Organisations-Admins und Plattform-Administratoren tun sie das nie.
- Name und E-Mail eines anderen Managers ändert nur, wer Organisations-Admin jeder
  Organisation ist, in der diese Person Manager ist.
- Beide Rollen können einem Admin keinen Zugang und keine Gruppenmitgliedschaft geben. Ein
  Organisations-Admin kann einem anderen Admin beides entziehen, ein Manager nicht.
- Organisations-Admins bearbeiten das eigene Konto nicht in der Benutzerliste, auch
  nicht, um Zugänge zu geben oder zu entziehen. Den eigenen Namen und die eigene
  E-Mail ändern sie im Profil.

² Der letzte Plattform-Administrator bleibt: Niemand kann dieses Konto löschen oder
ihm die Rolle entziehen.

Um eine Rolle zu ändern, die Person in der Benutzerliste öffnen und **Aktionen**
wählen:

- **Modus an:** **Zum Manager machen**, **Zum Organisations-Admin machen**,
  **Manager-Rolle entfernen** und **Organisations-Admin-Rolle entziehen** gelten für
  die geöffnete Organisation. Die Person muss dort Mitglied sein. Um einen
  Organisations-Admin zum Manager zu machen, zuerst die Admin-Rolle entziehen.
  **Rolle ändern** gibt oder entzieht die Rolle Plattform-Administrator.
- **Modus aus:** **Rolle ändern** bietet **Benutzer**, **Manager** und
  **Plattform-Administrator** an. Die Rolle Organisations-Admin fehlt dort, und es
  gibt kein **Aus Organisation entfernen**.

Ein Plattform-Administrator ist kein Mitglied einer neuen Organisation und erhält
deshalb keine Hilfeanfragen und Warnungen von ihr. Um sie zu erhalten, die neue
Organisation öffnen und einen Benutzer mit der eigenen E-Mail anlegen. Das Konto
bleibt gleich und tritt der Organisation bei.

### Von einer Version mit installationsweiten Managern aktualisieren

In älteren Versionen arbeitete ein Manager in der ganzen Installation. Das Update
macht jeden dieser Manager nur zum Manager der Standard-Organisation. Manager sehen
außerdem die Nutzungsbedingungen, die Datenschutzerklärung und das zentrale
Audit-Protokoll nicht mehr. Vor dem Update ein Backup erstellen.

Bei nur einer Organisation ist nichts weiter zu tun. Bei mehreren Organisationen nach
dem Update als Plattform-Administrator anmelden und prüfen:

1. Die Benutzerliste der Standard-Organisation öffnen. Arbeitet ein Manager nicht
   für sie, **Manager-Rolle entfernen** wählen.
2. Jede andere Organisation öffnen. Ihren Managern die Rolle mit **Zum Manager
   machen** geben. Fehlt eine Person in der Liste, dort zuerst einen Benutzer mit
   derselben E-Mail anlegen.
3. In jeder Organisation die Spalte **Rollen** im Tab **Mitglieder** ansehen.
   Mindestens eine Person braucht das Kennzeichen **Manager**,
   **Organisations-Admin** oder **Plattform-Administrator**. Ohne eine solche Person
   erhält niemand die Hilfeanfragen und Warnungen dieser Organisation.

### Backup wiederherstellen

Das ersetzt die ganze Datenbank. In allen Organisationen gehen die Änderungen
verloren, die neuer sind als das Backup.

1. Die Dienste stoppen, die die Datenbank verwenden:

   ```bash
   docker compose -f docker-compose.prod.yml stop \
     app queue-worker event-worker mqtt-listener scheduler reverb
   ```

2. Die Datenbank durch das Backup ersetzen. Der letzte Befehl löscht wartende Jobs,
   damit nach der Wiederherstellung kein alter Öffnungsbefehl ausgeführt wird:

   ```bash
   docker compose -f docker-compose.prod.yml exec -T db \
     sh -c 'dropdb -U "$POSTGRES_USER" --force "$POSTGRES_DB" && createdb -U "$POSTGRES_USER" "$POSTGRES_DB"'
   docker compose -f docker-compose.prod.yml exec -T db \
     sh -c 'pg_restore -U "$POSTGRES_USER" --exit-on-error -d "$POSTGRES_DB"' \
     < before-multi-organization.dump
   docker compose -f docker-compose.prod.yml exec redis redis-cli FLUSHALL
   ```

3. Enthält das Backup nur eine Organisation und wird der Modus nicht gebraucht,
   `MULTI_ORGANIZATION=false` setzen.

4. Die Container wie in Schritt 3 von
   [Organisation anlegen](#organisation-anlegen) neu erstellen. Danach anmelden und
   die Benutzerliste prüfen.

## Monitoring

- **Health-Endpoint**: `GET /up` (Laravel)
- **MQTT-Listener**: meldet Liveness per Heartbeat im Cache;
  `php artisan mqtt:health` ist der Docker-Healthcheck des
  `mqtt-listener`-Containers. Ein `autoheal`-Sidecar startet unhealthy
  Container automatisch neu. Hinweis: `autoheal` nutzt die Docker-Restart-API —
  Restarts erscheinen in den `autoheal`-Logs, nicht im `RestartCount`.
- **Offline-Erkennung**: Der Scheduler führt
  `php artisan locker:detect-offline` jede Minute aus

## Locker Client am Standort

Der Locker Client läuft als Docker-Container auf einem Raspberry Pi und steuert
ein RS485-Schlosspanel. Teile, Verkabelung, Installation, Inbetriebnahme,
Updates und Fehlerbehebung stehen im Abschnitt
[Raspberry-Pi-Controller](/de/dokumentation/raspberry-pi/).

## Hosting-Optionen

- **Self-Hosting**: alles selbst betreiben — volle Kontrolle, keine
  Softwarekosten
- **Gehostetes Backend**: wer nicht selbst hosten möchte, kann das zentrale
  Backend hosten lassen — siehe [Angebot auf der Website](/de/#hosting)
