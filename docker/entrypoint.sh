#!/bin/sh
set -e
mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
[ -f .env ] || { cp .env.example .env && php artisan key:generate --force; }
if [ "$SETUP" = "1" ]; then
    php artisan migrate --force
    php artisan db:seed --force
fi
exec "$@"
