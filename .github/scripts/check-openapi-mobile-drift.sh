#!/usr/bin/env bash
# Compare mobile-app/src/store/generatedApi.ts against RTK Query codegen output from
# the backend Scramble OpenAPI export (no running HTTP server required).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BACKEND="${ROOT}/locker-backend"
MOBILE="${ROOT}/mobile-app"
GENERATED="${MOBILE}/src/store/generatedApi.ts"

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"; rm -f "${MOBILE}/src/store/.generatedApi.ci-check.ts"' EXIT

OPENAPI_JSON="${TMP_DIR}/openapi.json"
TEMP_GENERATED="${MOBILE}/src/store/.generatedApi.ci-check.ts"

export APP_ENV=testing
export APP_KEY="${APP_KEY:-base64:2fl+K+k/ldi+OOyhBnyQmfnyWRCTno8/3E6xrFG29PE=}"
export APP_URL="${APP_URL:-http://open-locker.test}"
export APP_LOCALE=de
export APP_FALLBACK_LOCALE=en
export BROADCAST_CONNECTION=log
export DB_CONNECTION="${DB_CONNECTION:-pgsql}"
export DB_HOST="${DB_HOST:-127.0.0.1}"
export DB_PORT="${DB_PORT:-5432}"
export DB_DATABASE="${DB_DATABASE:-openapi_drift_testing}"
export DB_USERNAME="${DB_USERNAME:-postgres}"
export DB_PASSWORD="${DB_PASSWORD:-postgres}"
export APP_CONFIG_CACHE="${TMP_DIR}/config.php"
export APP_EVENTS_CACHE="${TMP_DIR}/events.php"
export APP_PACKAGES_CACHE="${TMP_DIR}/packages.php"
export APP_ROUTES_CACHE="${TMP_DIR}/routes.php"
export APP_SERVICES_CACHE="${TMP_DIR}/services.php"

if [[ "${DB_CONNECTION}" != pgsql ]]; then
  echo "This drift check requires PostgreSQL (DB_CONNECTION=pgsql); got '${DB_CONNECTION}'." >&2
  exit 1
fi

if [[ ! "${DB_DATABASE}" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
  echo "DB_DATABASE must match ^[A-Za-z_][A-Za-z0-9_]*$; got '${DB_DATABASE}'." >&2
  exit 1
fi

# APP_ENV is always testing here, so the guard is the database name.
shopt -s nocasematch
if [[ ! "${DB_DATABASE}" =~ (test|drift) ]]; then
  echo "Refusing migrate:fresh: DB_DATABASE '${DB_DATABASE}' must contain 'test' or 'drift'." >&2
  exit 1
fi
shopt -u nocasematch

ensure_postgres_database() {
  if ! command -v psql >/dev/null 2>&1; then
    echo "psql not found; assuming database '${DB_DATABASE}' already exists." >&2
    return 0
  fi

  export PGPASSWORD="${DB_PASSWORD}"
  local psql_args=(
    -h "${DB_HOST}"
    -p "${DB_PORT}"
    -U "${DB_USERNAME}"
    -d postgres
    -v ON_ERROR_STOP=1
  )

  if ! psql "${psql_args[@]}" -c "SELECT 1" >/dev/null 2>&1; then
    echo "PostgreSQL is not reachable at ${DB_HOST}:${DB_PORT}." >&2
    exit 1
  fi

  local exists
  exists="$(psql "${psql_args[@]}" -tAc "SELECT 1 FROM pg_database WHERE datname = '${DB_DATABASE}'" | tr -d '[:space:]')"
  if [[ "${exists}" != 1 ]]; then
    psql "${psql_args[@]}" -c "CREATE DATABASE \"${DB_DATABASE}\""
  fi
}

cd "${BACKEND}"

if [[ ! -f vendor/autoload.php ]]; then
  echo "Run composer install in locker-backend/ first." >&2
  exit 1
fi

ensure_postgres_database

# Scramble infers some column types from PostgreSQL here; Eloquent casts cover
# current models — uncast boolean/float columns may need explicit casts for stable OpenAPI.
# EGPCS keeps the shell's DB_* ahead of locker-backend/.env (same as the system E2E).
php -d variables_order=EGPCS artisan migrate:fresh --force --no-interaction
php -d variables_order=EGPCS artisan scramble:export --path="${OPENAPI_JSON}"

cd "${MOBILE}"

if [[ ! -d node_modules ]]; then
  echo "Run pnpm install in mobile-app/ first." >&2
  exit 1
fi

OPENAPI_SCHEMA_PATH="${OPENAPI_JSON}" \
  OPENAPI_OUTPUT_FILE="./src/store/.generatedApi.ci-check.ts" \
  pnpm exec rtk-query-codegen-openapi openapi-codegen.config.js

if diff -u "${GENERATED}" "${TEMP_GENERATED}" >"${TMP_DIR}/generated.diff"; then
  echo "OpenAPI codegen is in sync with ${GENERATED}."
  exit 0
fi

echo "::error::mobile-app/src/store/generatedApi.ts is out of sync with the backend OpenAPI spec." >&2
echo "" >&2
echo "Regenerate the client while the backend is running:" >&2
echo "  cd mobile-app && pnpm run generate:api" >&2
echo "" >&2
echo "Or verify sync locally without a running backend:" >&2
echo "  bash .github/scripts/check-openapi-mobile-drift.sh" >&2
echo "" >&2
echo "Diff:" >&2
cat "${TMP_DIR}/generated.diff" >&2
exit 1
