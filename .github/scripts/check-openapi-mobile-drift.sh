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

SQLITE_DB="${TMP_DIR}/openapi.sqlite"
OPENAPI_JSON="${TMP_DIR}/openapi.json"
TEMP_GENERATED="${MOBILE}/src/store/.generatedApi.ci-check.ts"

export APP_ENV=testing
export APP_KEY="${APP_KEY:-base64:2fl+K+k/ldi+OOyhBnyQmfnyWRCTno8/3E6xrFG29PE=}"
export APP_URL="${APP_URL:-http://open-locker.test}"
export APP_LOCALE=de
export APP_FALLBACK_LOCALE=en
export BROADCAST_CONNECTION=log
export DB_CONNECTION=sqlite
export DB_DATABASE="${SQLITE_DB}"
export APP_CONFIG_CACHE="${TMP_DIR}/config.php"
export APP_EVENTS_CACHE="${TMP_DIR}/events.php"
export APP_PACKAGES_CACHE="${TMP_DIR}/packages.php"
export APP_ROUTES_CACHE="${TMP_DIR}/routes.php"
export APP_SERVICES_CACHE="${TMP_DIR}/services.php"

cd "${BACKEND}"

if [[ ! -f vendor/autoload.php ]]; then
  echo "Run composer install in locker-backend/ first." >&2
  exit 1
fi

touch "${SQLITE_DB}"

# Scramble infers some column types from SQLite here; Eloquent casts cover current
# models — uncast boolean/float columns may need explicit casts for stable OpenAPI.
php artisan migrate --force --no-interaction
php artisan scramble:export --path="${OPENAPI_JSON}"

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
