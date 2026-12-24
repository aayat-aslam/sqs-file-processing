#!/usr/bin/env bash
set -e

READY_FILE=/tmp/app-ready
rm -f "$READY_FILE"

# Only the app container bootstraps the shared code volume, so the queue and
# scheduler containers never run composer or migrations concurrently with it.
if [ "${CONTAINER_ROLE:-app}" = "app" ]; then
    if [ ! -f vendor/autoload.php ]; then
        composer install --no-interaction --prefer-dist
    fi

    if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
        php artisan migrate --force
    fi
fi

touch "$READY_FILE"

exec "$@"
