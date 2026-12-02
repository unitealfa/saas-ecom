#!/bin/sh
set -eu

case "${DB_USERNAME:-}" in ''|root) exit 1 ;; esac
if [ -n "${AYDRA_FINAL_APP_DB_USER:-}" ]; then
    [ "$DB_USERNAME" != "$AYDRA_FINAL_APP_DB_USER" ]
fi
: "${APP_KEY:?APP_KEY requis}"
: "${AYDRA_DB_SECRET_FILE:?Chemin du secret MySQL requis}"
DB_PASSWORD=$(cat "$AYDRA_DB_SECRET_FILE")
REDIS_PASSWORD=$(cat /run/secrets/redis_password)
test -n "$DB_PASSWORD"
test -n "$REDIS_PASSWORD"
test -w /app/storage
test -w /app/bootstrap/cache
test -w /var/cache/aydra/views
export DB_PASSWORD REDIS_PASSWORD
exec "$@"
