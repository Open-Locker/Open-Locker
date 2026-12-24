#!/usr/bin/env bash
#
# Start the real backend image on empty databases, with and without ADMIN_EMAIL.
#
#   docker build -t locker-backend:test -f docker/8.4/Dockerfile .
#   docker/tests/first-admin-start.sh locker-backend:test
#
# The base image runs /etc/entrypoint.d in `sort -V` order, and its migrations
# are one of those scripts. Only a start of the image shows that
# first-admin:create runs after them, whatever the scripts are called.
#
# The script removes only the containers and the network that it creates.

set -euo pipefail

image="${1:?usage: first-admin-start.sh <image>}"
run="first-admin-start-$$"
email="first-admin@example.com"

cleanup() {
    docker ps -aq --filter "label=$run" | xargs -r docker rm -fv >/dev/null
    docker network rm "$run" >/dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
    echo "FAIL: $1" >&2
    exit 1
}

query() {
    docker exec "$run-db" psql -U postgres -d "$1" -tAc "$2"
}

# start_app <container> <database> <ADMIN_EMAIL>
start_app() {
    docker run -d --name "$run-$1" --label "$run" --network "$run" \
        -e APP_ENV=production \
        -e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" \
        -e AUTORUN_ENABLED=true \
        -e AUTORUN_LARAVEL_MIGRATION_ISOLATION=true \
        -e ADMIN_EMAIL="$3" \
        -e DB_CONNECTION=pgsql -e DB_HOST="$run-db" -e DB_DATABASE="$2" \
        -e DB_USERNAME=postgres -e DB_PASSWORD=postgres \
        -e CACHE_STORE=file -e SESSION_DRIVER=file -e QUEUE_CONNECTION=sync \
        -e BROADCAST_CONNECTION=log -e MAIL_MAILER=log \
        -e REVERB_APP_ID=test -e REVERB_APP_KEY=test -e REVERB_APP_SECRET=test \
        "$image" >/dev/null
}

# wait_until_up <container>: the health check of docker-compose.prod.yml.
wait_until_up() {
    for _ in $(seq 90); do
        if [ "$(docker inspect -f '{{.State.Running}}' "$run-$1")" != true ]; then
            docker logs "$run-$1" 2>&1 | tail -n 40 >&2
            fail "$1: the container stopped with exit code $(docker inspect -f '{{.State.ExitCode}}' "$run-$1")"
        fi
        if docker exec "$run-$1" curl -fs -o /dev/null http://localhost:8080/up; then
            return
        fi
        sleep 1
    done
    docker logs "$run-$1" 2>&1 | tail -n 40 >&2
    fail "$1: /up did not answer in 90 s"
}

# expect <what> <database> <query> <expected>
expect() {
    local actual
    actual="$(query "$2" "$3")"
    [ "$actual" = "$4" ] || fail "$1: expected '$4', got '$actual'"
    echo "ok: $1"
}

admins="select string_agg(u.email, ',') from user_roles r join users u on u.id = r.user_id"

docker network create --label "$run" "$run" >/dev/null
docker run -d --name "$run-db" --label "$run" --network "$run" \
    -e POSTGRES_PASSWORD=postgres postgres:17 >/dev/null
# The image first runs a temporary server that listens on the socket only.
for _ in $(seq 60); do
    docker exec "$run-db" pg_isready -h 127.0.0.1 -U postgres -q && break
    sleep 1
done
query postgres 'create database with_email' >/dev/null
query postgres 'create database without_email' >/dev/null

# Independent databases, so both first starts run at the same time.
start_app first with_email "$email"
start_app no-email without_email ""

wait_until_up first
expect 'the first start with ADMIN_EMAIL creates one administrator' with_email "$admins" "$email"

docker rm -f "$run-first" >/dev/null
start_app second with_email "$email"
wait_until_up second
expect 'the second start creates no second administrator' with_email "$admins" "$email"

wait_until_up no-email
expect 'a start without ADMIN_EMAIL creates no user' without_email 'select count(*) from users' 0
