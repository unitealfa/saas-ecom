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
if [ "${AYDRA_ISOLATION_MODE:-}" = dev ] && [ "${AYDRA_GMAIL_SMTP:-0}" != 1 ]; then
    test "${MAIL_MAILER:-}" = array
    test "${AYDRA_GMAIL_SMTP:-0}" = 0
    test -z "${MAIL_URL:-}"
fi
if [ "${AYDRA_GMAIL_SMTP:-0}" = '1' ]; then
    test "${MAIL_MAILER:-}" = smtp
    test "${MAIL_SCHEME:-}" = smtp
    test "${MAIL_HOST:-}" = smtp.gmail.com
    test "${MAIL_PORT:-}" = 587
    if [ "${AYDRA_ISOLATION_MODE:-}" = dev ]; then
        test "${MAIL_USERNAME:-}" = automatiquexmail@gmail.com
        test "${MAIL_FROM_ADDRESS:-}" = automatiquexmail@gmail.com
        test "${MAIL_FROM_NAME:-}" = Aydra
        test "${MAIL_SMTP_TIMEOUT:-}" = 20
    fi
    test "${MAIL_REQUIRE_TLS:-}" = true
    test "${MAIL_VERIFY_PEER:-}" = true
    MAIL_PASSWORD=$(cat /run/secrets/gmail_password)
    test -n "$MAIL_PASSWORD"
    unset MAIL_URL
    export MAIL_PASSWORD
fi
test -n "$DB_PASSWORD"
test -n "$REDIS_PASSWORD"
test -w /app/storage
test -w /app/bootstrap/cache
test -w /var/cache/aydra/views
export DB_PASSWORD REDIS_PASSWORD
exec "$@"
