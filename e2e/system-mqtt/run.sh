#!/usr/bin/env bash
# System E2E slice: REST -> event sourcing -> MQTT -> Mosquitto (mosquitto-go-auth
# against /api/mosq/*) -> locker-client createSimulatorApp + InMemoryLockerBus ->
# MQTT -> mqtt:listen -> read model.
#
# One command from a checkout: bash e2e/system-mqtt/run.sh
#
# The broker is the same plugin image production runs (iegomez/mosquitto-go-auth
# 2.1.0), built here because this harness does not require a Docker daemon.
# Anonymous clients are refused. The queue driver is the database, with one
# `queue:work --queue=events` process, so queued reactors publish only after
# the stored event commits (ADR-0033 / ADR-0054). Redis is not required.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
RUN_DIR="$ROOT/e2e/system-mqtt/.run"
SRC_DIR="$RUN_DIR/src"
HTTP_PORT="${E2E_HTTP_PORT:-18080}"
MQTT_PORT="${E2E_MQTT_PORT:-18883}"
# Immutable commit for release tag 2.1.0 (do not clone by mutable tag name).
GO_AUTH_COMMIT_SHA="9fbd6077e38dc58760620fdddaf8e061c6bf0e16"
GO_AUTH_RELEASE_LABEL="2.1.0"

mkdir -p "$RUN_DIR" "$SRC_DIR"

log() {
    printf '%s\n' "$*"
}

expected_mosquitto_source_sha256() {
    case "$1" in
        2.0.18) printf '%s\n' '25499231664bc5338f9f05eb1815f4d5878f0c6c97e03afb3463a7b139a7e775' ;;
        2.0.22) printf '%s\n' 'a2850bd168cd9f1baa954c30994167f9f8c54ee4966ef34738620a48f63657d5' ;;
        *)
            log "No pinned SHA256 for Mosquitto source v${1}; extend expected_mosquitto_source_sha256 in run.sh."
            return 1
            ;;
    esac
}

verify_file_sha256() {
    local expected="$1"
    local file="$2"
    local label="$3"
    local actual
    actual="$(sha256sum "$file" | awk '{ print $1 }')"
    if [[ "$actual" != "$expected" ]]; then
        log "${label} SHA256 mismatch: expected ${expected}, got ${actual}"
        exit 1
    fi
}

fetch_mosquitto_go_auth() {
    local dest="$1"
    local commit="$2"
    rm -rf "$dest"
    git init "$dest"
    (
        cd "$dest"
        git remote add origin https://github.com/iegomez/mosquitto-go-auth.git
        git fetch --depth 1 origin "$commit"
        git checkout FETCH_HEAD
        if [[ "$(git rev-parse HEAD)" != "$commit" ]]; then
            log "mosquitto-go-auth checkout mismatch: expected ${commit}, got $(git rev-parse HEAD)"
            exit 1
        fi
    )
}

need_packages() {
    command -v mosquitto >/dev/null && command -v go >/dev/null && command -v curl >/dev/null && [[ -f /usr/include/mosquitto.h ]]
}

if ! need_packages; then
    log "Installing mosquitto, headers, curl, and Go..."
    sudo apt-get update
    sudo DEBIAN_FRONTEND=noninteractive apt-get install -y mosquitto mosquitto-clients libmosquitto-dev golang-go curl
fi

if ! command -v composer >/dev/null; then
    log "Installing Composer..."
    curl -fsSL https://getcomposer.org/installer -o "$RUN_DIR/composer-setup.php"
    php "$RUN_DIR/composer-setup.php" --install-dir="$RUN_DIR" --filename=composer
    COMPOSER="$RUN_DIR/composer"
else
    COMPOSER="$(command -v composer)"
fi

if ! command -v pnpm >/dev/null; then
    log "pnpm is required (see locker-client/package.json packageManager)."
    exit 1
fi

if [[ ! -f "$ROOT/locker-backend/vendor/autoload.php" ]]; then
    log "Installing backend dependencies..."
    (cd "$ROOT/locker-backend" && "$COMPOSER" install --no-interaction --prefer-dist --no-progress)
fi

if [[ ! -d "$ROOT/locker-client/node_modules/mqtt" ]]; then
    log "Installing locker-client dependencies..."
    (cd "$ROOT/locker-client" && pnpm install --frozen-lockfile)
fi

# Ubuntu attaches the packaged AppArmor profile to the path /usr/sbin/mosquitto
# and only lets that path open /etc/mosquitto/**. A copy is a different path, so
# it can read this harness's config and go-auth plugin without sudo. An explicit
# MOSQUITTO_BIN is used as-is.
if [[ -n "${MOSQUITTO_BIN:-}" ]]; then
    MOSQUITTO_EXEC="$MOSQUITTO_BIN"
elif [[ -x /usr/sbin/mosquitto ]]; then
    cp -f /usr/sbin/mosquitto "$RUN_DIR/mosquitto"
    chmod 755 "$RUN_DIR/mosquitto"
    MOSQUITTO_EXEC="$RUN_DIR/mosquitto"
    log "Running Mosquitto from ${MOSQUITTO_EXEC} so the packaged AppArmor profile does not apply."
else
    MOSQUITTO_EXEC="$(command -v mosquitto)"
fi

if command -v ldd >/dev/null 2>&1 && ldd "$MOSQUITTO_EXEC" 2>&1 | grep -q 'not found'; then
    log "Mosquitto at ${MOSQUITTO_EXEC} cannot resolve its shared libraries:"
    ldd "$MOSQUITTO_EXEC" || true
    exit 1
fi

MOSQ_HELP="$("$MOSQUITTO_EXEC" -h 2>&1 || true)"
MOSQ_VERSION="$(printf '%s\n' "$MOSQ_HELP" | awk '/mosquitto version/ { print $3; exit }')"
if [[ -z "$MOSQ_VERSION" ]]; then
    log "Could not read the mosquitto version."
    exit 1
fi

GO_AUTH_SO="$RUN_DIR/go-auth.so"
STAMP="$RUN_DIR/go-auth.stamp"
WANT="go-auth-${GO_AUTH_COMMIT_SHA} mosquitto-${MOSQ_VERSION}"
if [[ ! -f "$GO_AUTH_SO" || "$(cat "$STAMP" 2>/dev/null || true)" != "$WANT" ]]; then
    log "Building mosquitto-go-auth ${GO_AUTH_RELEASE_LABEL} (${GO_AUTH_COMMIT_SHA}) against Mosquitto ${MOSQ_VERSION}..."
    rm -rf "$SRC_DIR/mosquitto-go-auth" "$SRC_DIR/mosquitto-src"
    fetch_mosquitto_go_auth "$SRC_DIR/mosquitto-go-auth" "$GO_AUTH_COMMIT_SHA"
    MOSQUITTO_TAR_SHA256="$(expected_mosquitto_source_sha256 "$MOSQ_VERSION")"
    curl -fsSL -o "$SRC_DIR/mosquitto.tar.gz" "https://github.com/eclipse-mosquitto/mosquitto/archive/refs/tags/v${MOSQ_VERSION}.tar.gz"
    verify_file_sha256 "$MOSQUITTO_TAR_SHA256" "$SRC_DIR/mosquitto.tar.gz" "Mosquitto v${MOSQ_VERSION} source tarball"
    tar -xzf "$SRC_DIR/mosquitto.tar.gz" -C "$SRC_DIR"
    mv "$SRC_DIR/mosquitto-${MOSQ_VERSION}" "$SRC_DIR/mosquitto-src"
    CFLAGS="-I${SRC_DIR}/mosquitto-src/include -I/usr/include -fPIC"
    (
        cd "$SRC_DIR/mosquitto-go-auth"
        # The archive step emits go-auth.h beside the sources. The shared build
        # includes that header, so both outputs have to stay in this directory.
        env CGO_CFLAGS="$CFLAGS" go build -buildmode=c-archive go-auth.go
        env CGO_CFLAGS="$CFLAGS" CGO_LDFLAGS="-shared" go build -buildmode=c-shared -o go-auth.so
        cp go-auth.so "$GO_AUTH_SO"
    )
    printf '%s\n' "$WANT" > "$STAMP"
fi

APP_KEY_FILE="$RUN_DIR/app.key"
if [[ ! -f "$APP_KEY_FILE" ]]; then
    php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$APP_KEY_FILE"
fi

export APP_NAME="Open Locker E2E"
export APP_ENV=local
export APP_KEY="$(cat "$APP_KEY_FILE")"
export APP_DEBUG=true
export APP_URL="http://127.0.0.1:${HTTP_PORT}"
export APP_LOCALE=de
export APP_FALLBACK_LOCALE=de
export LOG_CHANNEL=stderr
export LOG_LEVEL=info
export DB_CONNECTION="${DB_CONNECTION:-pgsql}"
export DB_HOST="${DB_HOST:-127.0.0.1}"
export DB_PORT="${DB_PORT:-5432}"
export DB_DATABASE="${DB_DATABASE:-e2e_testing}"
export DB_USERNAME="${DB_USERNAME:-postgres}"
export DB_PASSWORD="${DB_PASSWORD:-postgres}"
export CACHE_STORE=file
export SESSION_DRIVER=file
export QUEUE_CONNECTION=database
export BROADCAST_CONNECTION=log
export MAIL_MAILER=log
export BCRYPT_ROUNDS=4
export MQTT_BROKER_HOST=127.0.0.1
export MQTT_BROKER_PORT="$MQTT_PORT"
export MQTT_USERNAME=laravel_backend
export MQTT_PASSWORD=e2e-backend-password
export MQTT_PROVISIONING_USERNAME=provisioning_client
export MQTT_PROVISIONING_PASSWORD=e2e-provisioning-password
export MQTT_LISTENER_CLIENT_ID=e2e-listener
export MOSQ_HTTP_PASS=e2e-mosq-secret
export PHP_CLI_SERVER_WORKERS=4
export E2E_API_BASE="http://127.0.0.1:${HTTP_PORT}"
export E2E_BROKER_URL="mqtt://127.0.0.1:${MQTT_PORT}"
export E2E_USER_PASSWORD=e2e-user-password
export E2E_FIXTURE="$RUN_DIR/fixture.json"
export E2E_SCENARIO="$RUN_DIR/scenario.yml"
export E2E_CREDENTIALS="$RUN_DIR/credentials.json"
export OTEL_SDK_DISABLED=true

# Keep Laravel's bootstrap caches inside the harness. A developer
# bootstrap/cache/config.php would otherwise pin artisan, including the HTTP
# workers, to whatever database was cached on this machine.
mkdir -p "$RUN_DIR/cache"
export APP_CONFIG_CACHE="$RUN_DIR/cache/config.php"
export APP_ROUTES_CACHE="$RUN_DIR/cache/routes.php"
export APP_EVENTS_CACHE="$RUN_DIR/cache/events.php"
export APP_SERVICES_CACHE="$RUN_DIR/cache/services.php"
export APP_PACKAGES_CACHE="$RUN_DIR/cache/packages.php"

PIDS=()
CLEANED_UP=0
cleanup() {
    local status="$1"
    if [[ "$CLEANED_UP" -eq 1 ]]; then
        exit "$status"
    fi
    CLEANED_UP=1
    trap - EXIT INT TERM
    set +e
    local pid
    for pid in "${PIDS[@]+"${PIDS[@]}"}"; do
        kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
    done
    local attempt alive
    for attempt in 1 2 3 4 5 6 7 8 9 10; do
        alive=0
        for pid in "${PIDS[@]+"${PIDS[@]}"}"; do
            if kill -0 "$pid" 2>/dev/null; then
                alive=1
                break
            fi
        done
        if [[ "$alive" -eq 0 ]]; then
            break
        fi
        sleep 0.2
    done
    for pid in "${PIDS[@]+"${PIDS[@]}"}"; do
        if kill -0 "$pid" 2>/dev/null; then
            kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
        fi
    done
    wait 2>/dev/null || true
    if [[ "$status" -ne 0 ]]; then
        log "---- e2e failed; last log lines ----"
        local name
        for name in serve.log mqtt-listen.log queue.log mosquitto.log; do
            if [[ -f "$RUN_DIR/$name" ]]; then
                log "== $name =="
                tail -n 80 "$RUN_DIR/$name" || true
            fi
        done
    fi
    exit "$status"
}
trap 'cleanup $?' EXIT
trap 'cleanup 130' INT
trap 'cleanup 143' TERM

for port in "$HTTP_PORT" "$MQTT_PORT"; do
    if (echo >/dev/tcp/127.0.0.1/"$port") >/dev/null 2>&1; then
        log "Port ${port} is already in use."
        exit 1
    fi
done

validate_db_database_identifier() {
    if [[ ! "$DB_DATABASE" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
        log "Invalid DB_DATABASE \"${DB_DATABASE}\" (must match ^[A-Za-z_][A-Za-z0-9_]*\$)."
        exit 1
    fi
}

assert_safe_to_migrate_fresh() {
    if [[ "${APP_ENV}" == "testing" ]]; then
        return 0
    fi
    local nocasematch_was=0
    if shopt -q nocasematch; then
        nocasematch_was=1
    else
        shopt -s nocasematch
    fi
    if [[ "$DB_DATABASE" =~ (^|_)(e2e|test|testing)(_|$) ]]; then
        if [[ "$nocasematch_was" -eq 0 ]]; then
            shopt -u nocasematch
        fi
        return 0
    fi
    if [[ "$nocasematch_was" -eq 0 ]]; then
        shopt -u nocasematch
    fi
    log "Refusing migrate:fresh on database \"${DB_DATABASE}\"."
    log "Use a dedicated E2E database name (for example e2e_testing or open_locker_e2e)."
    exit 1
}

ensure_pgsql_database() {
    if [[ "$DB_CONNECTION" != "pgsql" ]]; then
        log "System E2E runs against PostgreSQL (DB_CONNECTION=pgsql). SQLite is not supported."
        exit 1
    fi
    if ! command -v pg_isready >/dev/null; then
        log "pg_isready not found. Install PostgreSQL client tools or start PostgreSQL 17."
        exit 1
    fi
    if ! pg_isready -h "$DB_HOST" -p "$DB_PORT" -q; then
        log "PostgreSQL is not accepting connections at ${DB_HOST}:${DB_PORT}."
        exit 1
    fi
    if ! command -v psql >/dev/null; then
        log "psql not found. Install PostgreSQL client tools."
        exit 1
    fi
    local db_exists
    db_exists="$(PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d postgres -v ON_ERROR_STOP=1 -tAc \
        "SELECT 1 FROM pg_database WHERE datname = '${DB_DATABASE}'")"
    if [[ "$db_exists" != "1" ]]; then
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d postgres -v ON_ERROR_STOP=1 \
            -c "CREATE DATABASE \"${DB_DATABASE}\""
    fi
}

rm -f "$RUN_DIR/fixture.json" "$RUN_DIR/scenario.yml" "$RUN_DIR/credentials.json"
rm -rf "$RUN_DIR/cache"
mkdir -p "$RUN_DIR/cache"

validate_db_database_identifier
assert_safe_to_migrate_fresh
ensure_pgsql_database

log "Migrating and seeding (PostgreSQL ${DB_HOST}:${DB_PORT}/${DB_DATABASE})..."
(
    cd "$ROOT/locker-backend"
    php -d variables_order=EGPCS artisan migrate:fresh --force --no-interaction
    php -d variables_order=EGPCS "$ROOT/e2e/system-mqtt/seed.php" "$E2E_FIXTURE"
)

cat > "$RUN_DIR/mosquitto.conf" <<EOF
per_listener_settings true
listener ${MQTT_PORT} 127.0.0.1
allow_anonymous false
auth_plugin ${GO_AUTH_SO}
auth_opt_backends http
auth_opt_cache false
auth_opt_log_level info
auth_opt_http_host 127.0.0.1
auth_opt_http_port ${HTTP_PORT}
auth_opt_http_getuser_uri /api/mosq/auth?mosq_secret=${MOSQ_HTTP_PASS}
auth_opt_http_aclcheck_uri /api/mosq/acl?mosq_secret=${MOSQ_HTTP_PASS}
auth_opt_http_with_tls false
auth_opt_http_timeout 5
auth_opt_http_params_mode json
# mosquitto-go-auth 2.1.0 reads http_method (default POST). It does not read
# getuser_method or aclcheck_method. POST is not a switch case, so this keeps
# the plugin on POST explicitly.
auth_opt_http_method post
log_dest stderr
log_type error
log_type warning
log_type notice
log_type information
persistence false
EOF

log "Starting API, Mosquitto, mqtt:listen, and the events worker..."
start_service() {
    # setsid makes the child its own session, so the EXIT trap can signal the
    # whole group (php workers included) without taking the shell with it.
    setsid "$@" &
    PIDS+=($!)
}

pushd "$ROOT/locker-backend" >/dev/null
MQTT_PUBLISHER_CLIENT_ID=e2e-http-publisher \
    start_service php -d variables_order=EGPCS artisan serve --host=127.0.0.1 --port="$HTTP_PORT" --no-reload \
    > "$RUN_DIR/serve.log" 2>&1
popd >/dev/null

ready=0
for _ in $(seq 1 50); do
    if curl -sf "$E2E_API_BASE/up" >/dev/null; then
        ready=1
        break
    fi
    sleep 0.2
done
if [[ $ready -ne 1 ]]; then
    log "Laravel did not become healthy."
    exit 1
fi

# ServeCommand copies only $_ENV into the HTTP workers. variables_order=EGPCS
# fills that array from this shell. These probes hit the workers, so a fallback
# to locker-backend/.env (wrong database or MOSQ_HTTP_PASS) fails here.
mosq_status() {
    curl -s -o "$RUN_DIR/auth-probe.body" -w '%{http_code}' \
        -H 'Content-Type: application/json' -H 'Accept: application/json' \
        -d "{\"username\":\"$1\",\"password\":\"$2\",\"clientid\":\"e2e-env-probe\"}" \
        "${E2E_API_BASE}/api/mosq/auth?mosq_secret=$3"
}
known_status="$(mosq_status "$MQTT_USERNAME" "$MQTT_PASSWORD" "$MOSQ_HTTP_PASS")"
unknown_status="$(mosq_status "e2e-env-probe-missing" "nope" "$MOSQ_HTTP_PASS")"
forged_status="$(mosq_status "$MQTT_USERNAME" "$MQTT_PASSWORD" "hostile-secret")"
login_status="$(curl -s -o "$RUN_DIR/login-probe.body" -w '%{http_code}' \
    -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -d "{\"email\":\"e2e-user@example.com\",\"password\":\"${E2E_USER_PASSWORD}\"}" \
    "${E2E_API_BASE}/api/login")"
if [[ "$known_status" != "200" || "$unknown_status" != "403" || "$forged_status" != "401" || "$login_status" != "200" ]]; then
    log "HTTP workers are not using the harness database and MOSQ_HTTP_PASS (backend ${known_status}, unknown ${unknown_status}, forged secret ${forged_status}, login ${login_status})."
    exit 1
fi
log "HTTP workers are using the harness PostgreSQL database and MOSQ_HTTP_PASS."

start_service "$MOSQUITTO_EXEC" -c "$RUN_DIR/mosquitto.conf" > "$RUN_DIR/mosquitto.log" 2>&1

ready=0
for _ in $(seq 1 50); do
    if grep -q "mosquitto version .* running" "$RUN_DIR/mosquitto.log" 2>/dev/null; then
        ready=1
        break
    fi
    sleep 0.2
done
if [[ $ready -ne 1 ]]; then
    log "Mosquitto did not start."
    exit 1
fi

pushd "$ROOT/locker-backend" >/dev/null
MQTT_PUBLISHER_CLIENT_ID=e2e-listener-publisher \
    start_service php -d variables_order=EGPCS artisan mqtt:listen \
    > "$RUN_DIR/mqtt-listen.log" 2>&1
MQTT_PUBLISHER_CLIENT_ID=e2e-worker-publisher \
    start_service php -d variables_order=EGPCS artisan queue:work --queue=events --sleep=1 --tries=3 --timeout=30 \
    > "$RUN_DIR/queue.log" 2>&1
popd >/dev/null

# `+` is special to grep, and current Laravel queue:work does not print
# "Processing jobs", so readiness is the listener's last subscription plus a
# live worker process.
worker_pid="${PIDS[-1]}"
ready=0
for _ in $(seq 1 50); do
    if grep -F -q "Subscribing to: locker/+/event" "$RUN_DIR/mqtt-listen.log" 2>/dev/null \
        && kill -0 "$worker_pid" 2>/dev/null; then
        ready=1
        break
    fi
    sleep 0.2
done
if [[ $ready -ne 1 ]]; then
    log "mqtt:listen or the events worker did not become ready."
    exit 1
fi

log "Running the locker-client simulator slice..."
(
    cd "$ROOT/locker-client"
    NODE_PATH="$ROOT/locker-client/node_modules" \
        pnpm exec ts-node --skip-project --transpile-only \
        --compiler-options '{"module":"commonjs","esModuleInterop":true,"moduleResolution":"node","strict":true}' \
        "$ROOT/e2e/system-mqtt/flow.ts"
)

log "Checking stored events..."
(
    cd "$ROOT/locker-backend"
    php -d variables_order=EGPCS "$ROOT/e2e/system-mqtt/assert-stored-events.php" "$E2E_FIXTURE"
)

log "System E2E slice passed."
