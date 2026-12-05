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
GO_AUTH_REF="2.1.0"

mkdir -p "$RUN_DIR" "$SRC_DIR"

log() {
    printf '%s\n' "$*"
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

MOSQ_HELP="$(mosquitto -h 2>&1 || true)"
MOSQ_VERSION="$(printf '%s\n' "$MOSQ_HELP" | awk '/mosquitto version/ { print $3; exit }')"
if [[ -z "$MOSQ_VERSION" ]]; then
    log "Could not read the mosquitto version."
    exit 1
fi

GO_AUTH_SO="$RUN_DIR/go-auth.so"
STAMP="$RUN_DIR/go-auth.stamp"
WANT="go-auth-${GO_AUTH_REF} mosquitto-${MOSQ_VERSION}"
if [[ ! -f "$GO_AUTH_SO" || "$(cat "$STAMP" 2>/dev/null || true)" != "$WANT" ]]; then
    log "Building mosquitto-go-auth ${GO_AUTH_REF} against Mosquitto ${MOSQ_VERSION}..."
    rm -rf "$SRC_DIR/mosquitto-go-auth" "$SRC_DIR/mosquitto-src"
    git clone --depth 1 --branch "$GO_AUTH_REF" https://github.com/iegomez/mosquitto-go-auth.git "$SRC_DIR/mosquitto-go-auth"
    curl -fsSL -o "$SRC_DIR/mosquitto.tar.gz" "https://github.com/eclipse-mosquitto/mosquitto/archive/refs/tags/v${MOSQ_VERSION}.tar.gz"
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
export DB_CONNECTION=sqlite
export DB_DATABASE="$RUN_DIR/e2e.sqlite"
export DB_BUSY_TIMEOUT=5000
export DB_JOURNAL_MODE=WAL
export DB_SYNCHRONOUS=NORMAL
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

PIDS=()
cleanup() {
    local status=$?
    set +e
    for pid in "${PIDS[@]+"${PIDS[@]}"}"; do
        kill -- "-$pid" 2>/dev/null || kill "$pid" 2>/dev/null || true
    done
    wait 2>/dev/null || true
    if [[ $status -ne 0 ]]; then
        log "---- e2e failed; last log lines ----"
        for name in serve.log mqtt-listen.log queue.log mosquitto.log; do
            if [[ -f "$RUN_DIR/$name" ]]; then
                log "== $name =="
                tail -n 80 "$RUN_DIR/$name" || true
            fi
        done
    fi
    exit "$status"
}
trap cleanup EXIT

for port in "$HTTP_PORT" "$MQTT_PORT"; do
    if (echo >/dev/tcp/127.0.0.1/"$port") >/dev/null 2>&1; then
        log "Port ${port} is already in use."
        exit 1
    fi
done

rm -f "$RUN_DIR/e2e.sqlite" "$RUN_DIR/e2e.sqlite-wal" "$RUN_DIR/e2e.sqlite-shm" \
    "$RUN_DIR/fixture.json" "$RUN_DIR/scenario.yml" "$RUN_DIR/credentials.json"
touch "$RUN_DIR/e2e.sqlite"

log "Migrating and seeding..."
(
    cd "$ROOT/locker-backend"
    php artisan migrate --force --no-interaction
    php "$ROOT/e2e/system-mqtt/seed.php" "$E2E_FIXTURE"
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
auth_opt_http_getuser_method post
auth_opt_http_aclcheck_method post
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
    start_service php artisan serve --host=127.0.0.1 --port="$HTTP_PORT" --no-reload \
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

start_service mosquitto -c "$RUN_DIR/mosquitto.conf" > "$RUN_DIR/mosquitto.log" 2>&1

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
    start_service php artisan mqtt:listen \
    > "$RUN_DIR/mqtt-listen.log" 2>&1
MQTT_PUBLISHER_CLIENT_ID=e2e-worker-publisher \
    start_service php artisan queue:work --queue=events --sleep=1 --tries=3 --timeout=30 \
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
    php "$ROOT/e2e/system-mqtt/assert-stored-events.php" "$E2E_FIXTURE"
)

log "System E2E slice passed."
