---
title: Loslegen
description: Lokale Entwicklungsumgebung für Backend, Mobile App und Locker Client aufsetzen.
sidebar:
  order: 2
---

Diese Anleitung richtet eine lokale Entwicklungsumgebung ein. Für ein
Produktions-Deployment siehe [Betrieb](/dokumentation/operations/).

## Voraussetzungen

- **Docker** & Docker Compose
- **PHP 8.4+** und **Composer** (Backend)
- **Node.js 22+** und **pnpm** (Mobile App, Locker Client, Website)
- **just** (Task-Runner, optional aber empfohlen)

## Repository klonen

```bash
git clone https://github.com/Open-Locker/Open-Locker.git
cd Open-Locker
```

## Backend

```bash
cp locker-backend/.env.example locker-backend/.env
```

In `locker-backend/.env` mindestens konfigurieren:

- `APP_URL` — URL des Backends
- `DB_PASSWORD` — Datenbank-Passwort
- `MOSQ_HTTP_PASS` — gemeinsames Geheimnis für die Authentifizierung zwischen MQTT-Broker und Backend

MQTT-Broker-Konfiguration erzeugen und Stack starten:

```bash
just setup-mqtt          # erzeugt mosquitto.conf aus dem Template

cd locker-backend
docker compose up -d     # Postgres, Mosquitto, Redis, App
docker compose exec app php artisan migrate --seed
```

Vor dem ersten Start `ADMIN_EMAIL` setzen oder den ersten Admin explizit
anlegen:

```bash
docker compose exec app php artisan first-admin:create admin@example.com
```

Der Admin setzt sein Passwort über „Passwort vergessen“, daher muss der
Mailversand funktionieren. Das Admin-Panel ist dann unter `<APP_URL>/admin`
erreichbar.

Entwicklung und PHPUnit laufen in diesem Docker-Stack gegen PostgreSQL 17
(Service `db`). Laravel Sail ist der Kommando-Wrapper. Tests nutzen kein
SQLite. `phpunit.xml` wählt die Datenbank `testing` und den Host `db`, ohne
diese Werte zu erzwingen, damit ein Host-Override weiter gilt.

```bash
cd locker-backend
./vendor/bin/sail up -d
./vendor/bin/sail composer test
./vendor/bin/sail artisan test
./vendor/bin/sail composer quality
```

Ein neues Postgres-Volume legt `testing` automatisch an. Existiert das Volume
schon, einmalig anlegen:

```bash
./vendor/bin/sail exec db psql -U sail -d locker -c "CREATE DATABASE testing;"
```

Vom Repository-Root nutzen der System-Harness und der OpenAPI-Drift-Check
ebenfalls PostgreSQL 17 (`e2e_testing` und `openapi_drift_testing`):

```bash
bash e2e/system-mqtt/run.sh
bash .github/scripts/check-openapi-mobile-drift.sh
```

## Mobile App

```bash
cd mobile-app
cp .env.example .env
pnpm install
```

In `.env` `EXPO_PUBLIC_API_BASE_URL` auf das laufende Backend einschließlich
`/api` setzen.

Die App verbindet sich mit dem Reverb-Server, den das Backend meldet. Der lokale
Stack meldet `localhost` auf Port `8080` (`FORWARD_REVERB_PORT`). Wie ein Gerät
ihn erreicht, hängt vom Gerät ab:

- **iOS-Simulator:** funktioniert ohne Weiteres; er nutzt das Netzwerk des
  Rechners.
- **Android-Emulator oder Android-Handy per USB:** den Port weiterleiten, sonst
  erscheinen Live-Updates als pausiert:

  ```bash
  adb reverse tcp:8080 tcp:8080
  ```

- **iPhone (auch per USB) oder jedes Handy im WLAN:** `VITE_REVERB_HOST` in
  `locker-backend/.env` auf die LAN-Adresse des Rechners setzen und die
  Container mit `docker compose up -d` in `locker-backend/` neu erstellen.
  `docker compose restart` behält den alten Wert.

`pnpm start` erwartet einen installierten **Expo Development Client**; mit
`pnpm android` oder `pnpm ios` wird er gebaut. Für den eingeschränkteren
Workflow mit **Expo Go** dient `pnpm start:go`.

Der API-Client wird aus der live generierten OpenAPI-Spezifikation des laufenden
Backends unter `/docs/api.json` erzeugt. Nach Änderungen am API-Vertrag:

```bash
pnpm generate:api        # Backend muss laufen
```

Vor dem Pushen: `pnpm check` (Typecheck + Lint + Format + expo-doctor).

## Locker Client

```bash
cd locker-client
pnpm install
pnpm dev                 # startet den Client lokal
```

Der Client braucht eine `config/locker-config.yml` und eine `.env` mit
`PROVISIONING_TOKEN`. Details zur Hardware stehen in der
[Stückliste](https://github.com/Open-Locker/Open-Locker/blob/main/docs/Bill-of-Materials.de.md).

## ESP32-Firmware

Siehe [ESP32-Firmware entwickeln](/de/dokumentation/esp32-development/).

## Website

```bash
cd website
pnpm install
pnpm dev                 # http://localhost:4321
```
