# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Repository Reality Check

This is a **monorepo** for the Open-Locker IoT locker-sharing system. The three
actively-developed components are:

- **`locker-backend/`** — Laravel 12 REST API + Filament admin panel. Source of truth for data, auth, and the OpenAPI spec. Uses **event sourcing**.
- **`mobile-app/`** — React Native (Expo, TypeScript) end-user app. Consumes a **TypeScript RTK Query client generated from the backend's OpenAPI spec**.
- **`locker-client/`** — TypeScript/Node service that runs on a Raspberry Pi (in Docker). Bridges the backend (via **MQTT**) and physical hardware (via **RS485** lock boards).

Supporting: `hardware/` (KiCad designs), `docs/` (architecture + ADRs).

Trust package manifests, routes, and current source over historical
documentation when they disagree.

## Architecture Big Picture

**Data flow:** `Mobile App → Laravel API → MQTT (Mosquitto) → locker-client on Pi → RS485 → physical lockers`. The admin panel (Filament) is the only server-rendered UI; everything else is API-first.

**Event sourcing (backend).** Domain state changes flow through `spatie/laravel-event-sourcing`. When working in the backend, expect this structure under `locker-backend/app/`:
- `Aggregates/` — command handlers that record events
- `StorableEvents/` — the persisted domain events
- `Projectors/` — build read models from events
- `Reactors/` — side effects (e.g. publishing MQTT messages) in response to events

Do **not** mutate read-model state directly when an aggregate/event path exists — record the event and let projectors/reactors react.

**MQTT contract.** The backend publishes via typed outbound publisher services in `locker-backend/app/Mqtt/` (see ADR-0008). Mosquitto authenticates clients against the Laravel API (`/api/mosq/*`) via `mosquitto-go-auth`. Message-id vs transaction-id separation is defined in ADR-0002. The `locker-client` subscribes/publishes on the other end.

**Hardware comms live only in `locker-client/`, not the backend.** The backend never talks to hardware: `app/Services/LockerService.php` records an event, a Reactor publishes MQTT, and the `locker-client` issues the command to the dedicated RS485 lock board (`src/adapters/rs485/`, using the `serialport` package) behind the protocol-neutral `LockerBusPort` (ADR-0089). Serial operations are serialized with unlocks ahead of polling, and an unlock is never re-sent automatically. Waveshare/Modbus support was removed; `slaveId` and `modbus_connected` remain only as wire names in the MQTT contract.

**The codegen pipeline is a real cross-component contract:**
1. The backend exposes the OpenAPI spec **live** via Scramble at `/docs/api.json`; no exported specification is committed.
2. The mobile app regenerates its client with `pnpm run generate:api` in `mobile-app/`. `openapi-codegen.config.js` fetches the live specification from `EXPO_PUBLIC_API_BASE_URL`.

Changing an API response shape means regenerating the client **with the backend running**, or the mobile app's types drift.

## Commands

**Package manager for JS projects is `pnpm`** (both `mobile-app/` and `locker-client/` have `pnpm-lock.yaml`).

### Backend (`locker-backend/`, Laravel Sail + PostgreSQL 17)
Development and PHPUnit always run in Docker through Laravel Sail against
PostgreSQL 17 (Compose service `db`). There is no SQLite test database.
`phpunit.xml` sets `DB_HOST=db` and `DB_DATABASE=testing` without `force="true"`,
so CI's `DB_HOST=127.0.0.1` and any host override win.

```bash
cd locker-backend
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate --seed
composer dev                             # server + queue + logs + vite concurrently (primary dev loop)
./vendor/bin/sail composer test          # All PHPUnit tests
./vendor/bin/sail artisan test           # Same suite via Artisan
./vendor/bin/sail composer test:filter CompartmentControllerTest
./vendor/bin/sail composer format        # Pint autofix; format-check for CI
./vendor/bin/sail composer analyse       # PHPStan level 8 with a 1G memory limit
./vendor/bin/sail composer quality       # format-check + analyse + test
./vendor/bin/sail composer export:api    # Optional local Scramble export
```

A fresh Postgres volume creates `testing` from Sail's
`create-testing-database.sql`. An existing volume does not re-run init scripts:

```bash
./vendor/bin/sail exec db psql -U sail -d locker -c "CREATE DATABASE testing;"
```

`composer test:parallel` shares the `ol-test-*` cache paths in `phpunit.xml`,
so use `composer test`. Host PHPUnit against the published port:

```bash
DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=testing \
  DB_USERNAME=sail DB_PASSWORD=password \
  ./vendor/bin/phpunit
```

### Mobile App (`mobile-app/`)
```bash
pnpm start            # Expo dev client; start:go for Expo Go
pnpm ios | android    # Native builds
pnpm check            # typecheck + lint + format:check + expo-doctor (run before pushing)
pnpm test:ci          # Jest once (CI mode); pnpm test watches
pnpm generate:api     # Regenerate RTK Query client from the live backend OpenAPI URL (backend must be running)
pnpm typecheck        # tsc --noEmit
```

### Locker Client (`locker-client/`)
```bash
pnpm dev     # ts-node src/main.ts
pnpm build   # tsc
pnpm test    # builds, then runs node --test on dist
pnpm check   # typecheck + format check + lint
```
Runs as a Docker image from `ghcr.io/open-locker/locker-client`; pin an
immutable `client-v*` tag for beta or production. It needs
`config/locker-config.yml` and `.env` (`PROVISIONING_TOKEN`).

### Repo-level (`Justfile`)

Use Just 1.56+; MQTT and tracing workflows require Node 22+ and dependencies
installed with `just script-deps` (pnpm 11.25.0). Complex behavior lives in shared
TypeScript modules under `scripts/`, executed by tsx. Run `pnpm --dir scripts check`
and `pnpm --dir scripts test` for changes there
(Just must be installed for integration tests).
```bash
just setup-mqtt      # Generate mosquitto.conf from template (.env MOSQ_HTTP_PASS) + restart MQTT container
just install-hooks   # Set core.hooksPath to .githooks (per-project pre-commit dispatch)
```

## Project-Specific Rules

**ADRs:** full ADR, PR plan section or nothing, depending on the change. Follow
`adr-decision-required.mdc` and `adr-format-and-lifecycle.mdc`, even when no
documentation was requested.

### Backend conventions
- `declare(strict_types=1);` in all PHP files; PSR-12; full class imports (no inline FQCNs).
- Thin controllers → delegate to `app/Services/`. Form Requests for validation, JSON Resources for responses, Policies for authz.
- API-only (no public views except the Filament admin panel).
- Prefer feature tests for workflows; mock the MQTT boundary instead of locker hardware.
- Keep routes, resources, and controller types discoverable by Scramble.

## Shared Agent Rules (single source of truth)

The team's rules live in `.cursor/rules/` and are shared with Cursor. They are
**imported** below so Claude Code reads the *same* files — edit the `.mdc`, never a
copy. When the team adds a brand-new rule file, add one matching `@import` line here
(or in the component `CLAUDE.md`). Existing-file edits sync automatically.

Repo-wide rules:
@.cursor/rules/general/monorepo-architecture.mdc
@.cursor/rules/general/adr-decision-required.mdc
@.cursor/rules/general/adr-format-and-lifecycle.mdc

Component-specific rules load from `locker-backend/CLAUDE.md` and
`mobile-app/CLAUDE.md` when you work in those directories.
