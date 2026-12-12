#!/bin/bash
# Custom Railpack start script (overrides Railpack's default Laravel one).
# Same as the default, except migrations ALWAYS run, so a deploy can never ship
# code that needs new columns to a database that doesn't have them yet.

set -e

echo "Running migrations ..."
php artisan migrate --force

# https://laravel.com/docs/12.x/filesystem#the-public-disk
php artisan storage:link
# https://laravel.com/docs/12.x/deployment#optimization
php artisan optimize:clear
php artisan optimize

echo "Starting Laravel server ..."

# Start the FrankenPHP server
docker-php-entrypoint --config /Caddyfile --adapter caddyfile 2>&1
