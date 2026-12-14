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

Backend development and PHPUnit always run in Docker through Laravel Sail
against PostgreSQL 17. Tests do not use SQLite.

From `locker-backend/`, after copying `.env.example` to `.env`
(`APP_SERVICE=app`, `DB_USERNAME=sail`, `DB_PASSWORD=password`):

```bash
./vendor/bin/sail up -d
./vendor/bin/sail composer test
./vendor/bin/sail artisan test
./vendor/bin/sail composer test:filter CompartmentControllerTest
```

`phpunit.xml` sets `DB_CONNECTION=pgsql`, `DB_HOST=db` (the Compose service),
`DB_PORT=5432`, `DB_DATABASE=testing`, `DB_USERNAME=sail`, and
`DB_PASSWORD=password` without `force="true"`. A variable already in the
environment wins. CI exports `DB_HOST=127.0.0.1` and `postgres` / `postgres`
before PHPUnit starts. On the host, against the published Sail port:

```bash
DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=testing \
  DB_USERNAME=sail DB_PASSWORD=password \
  ./vendor/bin/phpunit
```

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
- Run focused tests with `./vendor/bin/sail composer test:filter Name`; use
  `./vendor/bin/sail composer test` for the complete PHPUnit suite.
