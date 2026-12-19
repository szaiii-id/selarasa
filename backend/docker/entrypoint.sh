#!/bin/sh

set -e

# Production runs with cached config; local/CI keeps the clear-on-boot
# behaviour so bind-mounted source changes are picked up immediately.
if [ "${APP_ENV:-local}" = "production" ]; then
    php artisan config:cache
else
    php artisan config:clear
    php artisan cache:clear
fi

# Schema migrations run before the server starts. With multiple replicas,
# run this once as a one-off job instead (see docs/deployment.md).
php artisan migrate --force

# Demo users have well-known passwords, so seeding is opt-in. docker-compose
# enables it for local development; never enable it in production.
if [ "${RUN_SEEDERS:-false}" = "true" ]; then
    php artisan db:seed --class=UserSeeder --force
fi

exec docker-php-entrypoint frankenphp run --config /etc/caddy/Caddyfile
