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
- **PHP 8.4+** und **Composer**, optional: nur für `composer dev` auf dem eigenen Rechner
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
# PHP-Abhängigkeiten installieren und APP_KEY in .env einmal erzeugen. Der
# App-Container bindet diesen Ordner ein, daher muss vendor/ hier liegen. Dafür
# ist kein PHP auf dem Rechner nötig. Der Befehl läuft als dein Benutzer und
# kann daher .env schreiben:
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" \
  -w /var/www/html laravelsail/php84-composer:latest \
  sh -c "composer install --ignore-platform-reqs && (grep -q '^APP_KEY=.' .env || php artisan key:generate)"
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
erreichbar. Tests und Checks laufen gegen PostgreSQL 17. Für einen schnellen Start laufen
sie über Laravel Sail im oben gestarteten Stack:

```bash
./vendor/bin/sail composer test       # Tests
./vendor/bin/sail composer quality    # Format-Check + statische Analyse + Tests
```

Für die langfristige Entwicklung PHP 8.4 (mit `pdo_pgsql`) und Composer lokal
installieren. Befehle starten dann schneller und laufen in jedem Worktree. Die
App nutzt das Postgres des Stacks über `DB_HOST=127.0.0.1` aus `.env.example`:

```bash
composer dev                          # Server + Queue + Logs + Vite parallel
composer test                         # Tests
composer quality                      # Format-Check + statische Analyse + Tests
```

Gab es das Datenbank-Volume schon vorher, die Test-Datenbank einmal anlegen, wie
in der [Backend-README](https://github.com/Open-Locker/Open-Locker/tree/main/locker-backend#development)
beschrieben.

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
