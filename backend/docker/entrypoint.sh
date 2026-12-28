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

DEFAULT_ROLE=false
if [ "$#" -eq 0 ]; then
    set -- frankenphp run --config /etc/caddy/Caddyfile
    DEFAULT_ROLE=true
fi

# One image serves app, worker, and scheduler. Migrations run by default only
# for the HTTP app role; worker/scheduler containers must not race migrations
# on boot (set RUN_MIGRATIONS=true explicitly for a one-off migration job).
RUN_MIGRATIONS="${RUN_MIGRATIONS:-auto}"
if [ "$RUN_MIGRATIONS" = "auto" ]; then
    if [ "$DEFAULT_ROLE" = "true" ]; then
        RUN_MIGRATIONS=true
    else
        RUN_MIGRATIONS=false
    fi
fi

if [ "$RUN_MIGRATIONS" = "true" ]; then
    php artisan migrate --force
fi

# Serve uploaded catalog images from the public disk. The HTTP app role owns
# the relative symlink; workers and schedulers do not serve static files.
if [ "$DEFAULT_ROLE" = "true" ]; then
    if [ -d public/storage ] && [ ! -L public/storage ]; then
        echo "public/storage is a real directory; skipping storage link." >&2
    elif [ "$(readlink public/storage 2>/dev/null || true)" != "../storage/app/public" ]; then
        mkdir -p storage/app/public
        rm -f public/storage
        ln -s ../storage/app/public public/storage
    fi
fi

# Demo users have well-known passwords, so seeding is opt-in. docker-compose
# enables it for local development; never enable it in production.
if [ "${RUN_SEEDERS:-false}" = "true" ]; then
    php artisan db:seed --class=UserSeeder --force
fi

# Use exec so the PHP process (FrankenPHP, queue:work, or schedule:work)
# becomes PID 1 and receives SIGTERM directly for graceful shutdown.
exec docker-php-entrypoint "$@"
