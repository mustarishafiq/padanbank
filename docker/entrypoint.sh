#!/bin/sh
set -e
mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
[ -f .env ] || cp .env.example .env
# One key for the app and the worker, in a shared volume. If they differ, the worker cannot open webhook secrets.
if [ -z "$APP_KEY" ]; then
    [ -s storage/app/app.key ] || (umask 077 && php artisan key:generate --show --no-ansi > storage/app/app.key)
    APP_KEY=$(cat storage/app/app.key)
    export APP_KEY
fi
if [ "$SETUP" = "1" ]; then
    php artisan migrate --force
    php artisan db:seed --force
fi
exec "$@"
