---
description: Open-Locker backend testing deltas
alwaysApply: false
---
# Testing Deltas (Beyond Boost)

Boost already defines baseline Laravel and PHPUnit behavior. Keep this rule
focused on Open-Locker specifics.

## Domain-Critical Scenarios

- Prioritize feature coverage for compartment access, opening, provisioning,
  command responses, and event-sourced projections.
- Assert both the API/domain outcome and the relevant projected persistence
  state or published side effect.
- Include authorization checks for user vs. admin-only endpoints.

## Integration Boundaries

- Mock MQTT publishers and other external boundaries where appropriate.
- Backend tests must not require `locker-client`, `locker-firmware` or a live RS485 lock board.

## Database

Backend development and PHPUnit run against PostgreSQL 17. Tests do not use
SQLite. Two setups run the same checks; `locker-backend/README.md`
("Development") has the full steps:

- **Local PHP** (preferred for long-term work): `php` and `composer` on the
  host, Postgres from `./vendor/bin/sail up -d db`. Run `composer quality`,
  `composer test:filter CompartmentControllerTest`.
- **Sail** (quick start, only Docker): `./vendor/bin/sail up -d`, then
  `./vendor/bin/sail composer quality`.

Use the local PHP when `php` and `locker-backend/vendor/` exist; otherwise use
Sail. The Boost guidelines in `AGENTS.md` say to run every command through
Sail; a local PHP is also correct. `.env.example` sets `DB_HOST=127.0.0.1` for the local PHP; Sail
containers get `db` from `docker-compose.yml`. `phpunit.xml` sets
`DB_DATABASE=testing`, `DB_USERNAME=sail` and `DB_PASSWORD=password` without
`force="true"`, so CI's `DB_HOST=127.0.0.1` and `postgres` / `postgres` win.

A fresh `sail-pgsql` volume creates `testing` from
`vendor/laravel/sail/database/pgsql/create-testing-database.sql`, mounted on
`/docker-entrypoint-initdb.d/`. Init scripts do not re-run for an existing
volume. Create the database once:

```bash
./vendor/bin/sail exec db psql -U sail -d locker -c "CREATE DATABASE testing;"
```

`RefreshDatabase` migrates once per process and rolls each test back.
`Tests\TestCase` also calls `migrate` so tests without that trait still have a
schema (`EventSourcingAtomicityTest` is one). Point PHPUnit at `testing`, not
the development database `locker`.

`composer test:parallel` shares the `ol-test-*` cache paths in `phpunit.xml`,
so the suite is `composer test`, not a parallel run.

## Practical Scope

- Default to feature tests; only add unit tests for isolated pure logic.
- Run focused tests with `composer test:filter Name`; use `composer test` for
  the complete PHPUnit suite. Prefix both with `./vendor/bin/sail` in Sail.
