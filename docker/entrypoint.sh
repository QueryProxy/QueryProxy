#!/usr/bin/env bash
set -euo pipefail

ENTRYPOINT_DIR="$(cd "$(dirname "$0")" && pwd)"

cd /var/www/html

# Everything that must survive a container replacement lives in one directory,
# so a plain `docker run` needs a single volume:
#   -v queryproxy-data:/var/www/html/storage/app
# It holds the SQLite database, the generated APP_KEY and the result files.
DATA_DIR=/var/www/html/storage/app

# Volumes created by QueryProxy <= 0.1.1 kept the database and key under
# /var/www/html/database; keep using them so upgrades don't lose data.
LEGACY_DIR=/var/www/html/database

# Secrets from files (Docker / Kubernetes secrets): NAME_FILE=/run/secrets/x
# supplies NAME for APP_KEY, DB_PASSWORD, MAIL_PASSWORD and the other variables
# listed in docker/secret-files.sh. NAME and NAME_FILE together is an error.
# This runs first, so APP_KEY_FILE counts as an explicit APP_KEY below.
# shellcheck source=docker/secret-files.sh
. "$ENTRYPOINT_DIR/secret-files.sh"
if ! load_secret_files; then
    exit 1
fi

# Zero-config bootstrap: env file, app key, SQLite database, migrations.
if [ ! -f .env ]; then
    cp .env.example .env
fi

# APP_KEY resolution, in order of preference:
#   1. An APP_KEY environment variable (recommended for production).
#   2. A key file on the data volume, so the key survives container rebuilds
#      and every process (web, worker, scheduler) uses the same one.
#   3. Generate one once and persist it to that key file.
if [ -n "${QUERYPROXY_KEY_FILE:-}" ]; then
    KEY_FILE="$QUERYPROXY_KEY_FILE"
elif [ -s "$LEGACY_DIR/.app_key" ]; then
    KEY_FILE="$LEGACY_DIR/.app_key"
else
    KEY_FILE="$DATA_DIR/.app_key"
fi

if [ -z "${APP_KEY:-}" ]; then
    if [ ! -s "$KEY_FILE" ]; then
        mkdir -p "$(dirname "$KEY_FILE")"
        (umask 077 && echo "base64:$(head -c 32 /dev/urandom | base64)" > "$KEY_FILE")
        # stderr, so `docker run --rm <image> php artisan key:generate --show`
        # stays capturable in a command substitution.
        echo "[entrypoint] Generated APP_KEY and stored it at ${KEY_FILE} (data volume)." >&2
        echo "[entrypoint] For production, prefer an explicit APP_KEY environment variable (or APP_KEY_FILE for a mounted secret)." >&2
        echo "[entrypoint] Generate one with: docker run --rm queryproxy/queryproxy php artisan key:generate --show" >&2
    fi
    APP_KEY="$(cat "$KEY_FILE")"
    export APP_KEY
fi

if [ -z "${DB_DATABASE:-}" ] && [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    if [ -f "$LEGACY_DIR/database.sqlite" ]; then
        DB_DATABASE="$LEGACY_DIR/database.sqlite"
    else
        DB_DATABASE="$DATA_DIR/database.sqlite"
    fi
    export DB_DATABASE
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ] && [ ! -f "$DB_DATABASE" ]; then
    mkdir -p "$(dirname "$DB_DATABASE")"
    touch "$DB_DATABASE"
fi

# Resolve a timeout variable the way App\Support\ExecutionTimeout does: a whole
# number of seconds greater than zero, capped at 86400 (24h). Anything else
# (text, empty, 0, negative) falls back to the default; a larger number is
# clamped to 86400. The cap is checked on the digit string (leading zeros
# stripped, then length, then value), so a value too big for shell arithmetic
# is clamped instead of overflowing. The result is left in RESOLVED_TIMEOUT.
# Arguments: variable name, value, default.
resolve_timeout() {
    local name="$1" value="$2" default="$3" max=86400 digits
    case "$value" in
        '' | *[!0-9]*)
            echo "[entrypoint] ${name}='${value}' is not a whole number of seconds; using ${default}." >&2
            RESOLVED_TIMEOUT="$default"
            ;;
        *)
            # Strip leading zeros so the value is never read as octal.
            digits="${value#"${value%%[!0]*}"}"
            if [ -z "$digits" ]; then
                echo "[entrypoint] ${name}='${value}' must be greater than zero; using ${default}." >&2
                RESOLVED_TIMEOUT="$default"
            elif [ "${#digits}" -gt "${#max}" ] || [ "$digits" -gt "$max" ]; then
                echo "[entrypoint] ${name}='${value}' exceeds the ${max} second maximum; using ${max}." >&2
                RESOLVED_TIMEOUT="$max"
            else
                RESOLVED_TIMEOUT="$digits"
            fi
            ;;
    esac
}

# Worker timings for supervisord.conf, derived from the single execution
# timeout so they can never drift apart: the worker's --timeout leaves the
# query 10s of headroom, supervisord waits another 10s before SIGKILL, and
# the queue's retry_after (config/queue.php) adds 30s on top of the timeout.
resolve_timeout QUERYPROXY_EXECUTION_TIMEOUT "${QUERYPROXY_EXECUTION_TIMEOUT:-300}" 300
EXECUTION_TIMEOUT="$RESOLVED_TIMEOUT"
QUERYPROXY_WORKER_TIMEOUT=$((EXECUTION_TIMEOUT + 10))
QUERYPROXY_WORKER_STOP_WAIT=$((EXECUTION_TIMEOUT + 20))
export QUERYPROXY_WORKER_TIMEOUT QUERYPROXY_WORKER_STOP_WAIT

# The migration worker (ADR-002 / ADR-007 Amendments, 2026-11-29) is timed from
# its own ceiling, QUERYPROXY_MIGRATION_TIMEOUT (default 3600, same rule as
# ExecutionTimeout::resolveMigration): --timeout is the ceiling + 10s and the
# `migrations` queue's retry_after (config/queue.php) is the ceiling + 30s.
# supervisord does NOT wait for a running migration on stop: a short, fixed
# grace period, so a restart interrupts it instead of blocking for up to hours
# (the reaper classifies the interruption, ADR-031).
resolve_timeout QUERYPROXY_MIGRATION_TIMEOUT "${QUERYPROXY_MIGRATION_TIMEOUT:-3600}" 3600
MIGRATION_TIMEOUT="$RESOLVED_TIMEOUT"
QUERYPROXY_MIGRATION_WORKER_TIMEOUT=$((MIGRATION_TIMEOUT + 10))
QUERYPROXY_MIGRATION_WORKER_STOP_WAIT=30
export QUERYPROXY_MIGRATION_WORKER_TIMEOUT QUERYPROXY_MIGRATION_WORKER_STOP_WAIT

# Read a boolean switch like PHP's FILTER_VALIDATE_BOOLEAN: 1, true, on, yes
# (any case) are true. 0, false, off, no and empty are false; anything else is
# false too, with a warning, so a typo never turns a worker off silently.
# Result in RESOLVED_BOOL. Arguments: variable name, value.
resolve_bool() {
    local name="$1" value
    value="$(printf '%s' "$2" | tr '[:upper:]' '[:lower:]')"
    case "$value" in
        1 | true | on | yes) RESOLVED_BOOL=true ;;
        '' | 0 | false | off | no) RESOLVED_BOOL=false ;;
        *)
            echo "[entrypoint] ${name}='${2}' is not a boolean (1, true, on, yes / 0, false, off, no); treating it as false." >&2
            RESOLVED_BOOL=false
            ;;
    esac
}

# The migration worker starts only when the feature is on
# (QUERYPROXY_MIGRATIONS_ENABLED, default false) and this container is meant to
# run it (QUERYPROXY_RUN_MIGRATION_WORKER, default true). Both read through
# resolve_bool. supervisord needs a literal true/false for autostart, left in
# QUERYPROXY_START_MIGRATION_WORKER.
resolve_migration_worker_gate() {
    local enabled run
    resolve_bool QUERYPROXY_MIGRATIONS_ENABLED "${QUERYPROXY_MIGRATIONS_ENABLED:-false}"
    enabled="$RESOLVED_BOOL"
    resolve_bool QUERYPROXY_RUN_MIGRATION_WORKER "${QUERYPROXY_RUN_MIGRATION_WORKER:-true}"
    run="$RESOLVED_BOOL"
    if [ "$enabled" = "true" ] && [ "$run" = "true" ]; then
        QUERYPROXY_START_MIGRATION_WORKER=true
    else
        QUERYPROXY_START_MIGRATION_WORKER=false
    fi
    export QUERYPROXY_START_MIGRATION_WORKER
}
resolve_migration_worker_gate

# Only the container that serves the app migrates, seeds and warms caches.
# One-off commands (`docker run --rm <image> php artisan ...`) and split
# worker/scheduler containers just inherit the environment resolved above.
if [ "${1:-}" = "supervisord" ]; then
    php artisan migrate --force

    # First-boot administrator, so a fresh instance has someone to log in as.
    # --if-none makes this a no-op once the instance has any user, so leaving
    # the variables set across restarts is harmless (still: unset them once the
    # account exists, they stay readable in `docker inspect`).
    if [ -n "${QUERYPROXY_ADMIN_EMAIL:-}" ] && [ -n "${QUERYPROXY_ADMIN_PASSWORD:-}" ]; then
        php artisan queryproxy:create-admin --if-none --no-interaction \
            --name="${QUERYPROXY_ADMIN_NAME:-Admin}" \
            --email="$QUERYPROXY_ADMIN_EMAIL" \
            --password="$QUERYPROXY_ADMIN_PASSWORD" \
            || echo "[entrypoint] Could not create the administrator account; fix the values above and run 'php artisan queryproxy:create-admin' in the container." >&2
    fi

    if [ "${QUERYPROXY_SEED_DEMO:-false}" = "true" ] && [ ! -f "$DATA_DIR/.demo-seeded" ]; then
        if [ "${APP_ENV:-production}" = "production" ] && [ "${QUERYPROXY_SEED_DEMO_FORCE:-false}" != "true" ]; then
            echo "[entrypoint] QUERYPROXY_SEED_DEMO=true ignored: refusing to seed demo accounts while APP_ENV=production." >&2
            echo "[entrypoint] Set QUERYPROXY_SEED_DEMO_FORCE=true as well if this instance really should carry demo data." >&2
        else
            php artisan db:seed --force
            touch "$DATA_DIR/.demo-seeded"
        fi
    fi

    php artisan storage:link >/dev/null 2>&1 || true
    php artisan config:cache
    php artisan route:cache
fi

exec "$@"
