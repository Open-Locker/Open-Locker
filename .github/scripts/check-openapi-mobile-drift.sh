#!/usr/bin/env bash
# Compare mobile-app/src/store/generatedApi.ts against RTK Query codegen output from
# the backend Scramble OpenAPI export (no running HTTP server required).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BACKEND="${ROOT}/locker-backend"
MOBILE="${ROOT}/mobile-app"
SQLITE_DB="${BACKEND}/storage/framework/ci-openapi.sqlite"
OPENAPI_JSON="${BACKEND}/storage/framework/ci-openapi.json"
GENERATED="${MOBILE}/src/store/generatedApi.ts"

export APP_ENV=testing
export APP_KEY="${APP_KEY:-base64:2fl+K+k/ldi+OOyhBnyQmfnyWRCTno8/3E6xrFG29PE=}"
export APP_URL="${APP_URL:-http://open-locker.test}"
export BROADCAST_CONNECTION=log
export DB_CONNECTION=sqlite
export DB_DATABASE="${SQLITE_DB}"

cd "${BACKEND}"

if [[ ! -f vendor/autoload.php ]]; then
  echo "Run composer install in locker-backend/ first." >&2
  exit 1
fi

rm -f "${SQLITE_DB}" "${OPENAPI_JSON}"
touch "${SQLITE_DB}"

php artisan migrate --force --no-interaction
php artisan scramble:export --path="${OPENAPI_JSON}"

cd "${MOBILE}"

if [[ ! -d node_modules ]]; then
  echo "Run pnpm install in mobile-app/ first." >&2
  exit 1
fi

OPENAPI_SCHEMA_PATH="${OPENAPI_JSON}" pnpm exec rtk-query-codegen-openapi openapi-codegen.config.js

if git -C "${ROOT}" diff --quiet -- "${GENERATED#${ROOT}/}"; then
  echo "OpenAPI codegen is in sync with ${GENERATED}."
  exit 0
fi

echo "::error::mobile-app/src/store/generatedApi.ts is out of sync with the backend OpenAPI spec." >&2
echo "" >&2
echo "Regenerate the client while the backend is running:" >&2
echo "  cd mobile-app && pnpm run generate:api" >&2
echo "" >&2
echo "Diff:" >&2
git -C "${ROOT}" diff -- "${GENERATED#${ROOT}/}" >&2
git -C "${ROOT}" checkout -- "mobile-app/src/store/generatedApi.ts"
exit 1