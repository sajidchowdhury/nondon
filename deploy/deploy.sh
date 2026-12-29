#!/usr/bin/env bash
#
# Nondon ERP — release script. Run it on the server from the project root:
#
#     bash deploy/deploy.sh              # dependencies, migrations, caches, OPcache reload
#     bash deploy/deploy.sh --assets     # the same, plus a frontend build (npm ci && npm run build)
#     bash deploy/deploy.sh --no-maintenance   # skip the short maintenance window
#     bash deploy/deploy.sh --seed             # FIRST DEPLOY ONLY: run the seeders too
#
# --seed reads NONDON_ADMIN_PASSWORD from .env for the first admin, then empties
# that line itself — the password never reaches the config cache or outlives
# the deploy. Seeders are NOT run on later releases on purpose: they would
# re-create seed data an admin has deliberately renamed or removed.
#
# Safe to run again at any time (every step is idempotent). It REFUSES to run
# while .env has APP_DEBUG=true: a server must never show error pages.
#
set -euo pipefail

cd "$(dirname "$0")/.."

say()  { printf '\033[1;32m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"; }
warn() { printf '\033[1;33m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"; }
die()  { printf '\033[1;31m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"; exit 1; }

BUILD_ASSETS=0
MAINTENANCE=1
SEED=0
for arg in "$@"; do
    case "$arg" in
        --assets) BUILD_ASSETS=1 ;;
        --seed) SEED=1 ;;
        --no-maintenance) MAINTENANCE=0 ;;
        *) die "unknown option: $arg (valid: --assets, --no-maintenance, --seed)" ;;
    esac
done

[ -f .env ] || die ".env is missing — copy .env.example to .env and fill it in first (docs/09 §4)."
grep -qE '^APP_KEY=base64:' .env || die "APP_KEY is not set in .env — run: php artisan key:generate"

if grep -qE '^APP_DEBUG=true' .env; then
    die "APP_DEBUG=true in .env — a server must never show error pages. Set APP_DEBUG=false and rerun."
fi
if ! grep -qE '^APP_ENV=production' .env; then
    warn "APP_ENV is not 'production' in .env — continuing, but fix it (APP_ENV=production)."
fi

# Keep the app up whatever happens below.
WENT_DOWN=0
bring_up() { if [ "$WENT_DOWN" = 1 ]; then php artisan up >/dev/null 2>&1 || true; fi; }
trap bring_up EXIT

say "1/8  PHP dependencies (no dev tools, optimized classmap)"
command -v composer >/dev/null 2>&1 || die "composer not found — see docs/09 §2.3"
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress

if [ "$BUILD_ASSETS" = 1 ]; then
    say "2/8  Frontend build (npm ci + vite build)"
    npm ci --no-audit --no-fund
    npm run build
else
    say "2/8  Frontend build skipped (public/build must already exist — use --assets after a fresh clone)"
    [ -f public/build/manifest.json ] || die "public/build/manifest.json is missing — run again with --assets"
fi

say "3/8  Storage skeleton + public disk link (product photos)"
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public storage/app/private storage/app/evidence bootstrap/cache
if [ -L public/storage ]; then
    say "     public/storage already linked"
else
    php artisan storage:link
fi
# Both the deploying user and PHP-FPM (www-data) write under storage/ and
# bootstrap/cache/. Group-writable with the setgid bit, so uploads and compiled
# views created by one are replaceable by the other. Best effort: no-op when
# the group does not exist or the files are not ours.
if getent group www-data >/dev/null 2>&1; then
    chgrp -R www-data storage bootstrap/cache 2>/dev/null || true
    chmod -R g+rwX storage bootstrap/cache 2>/dev/null || true
    find storage bootstrap/cache -type d -exec chmod g+s {} + 2>/dev/null || true
fi

if [ "$MAINTENANCE" = 1 ]; then
    say "4/8  Maintenance mode on (retry in 10 s — clients wait instead of failing)"
    php artisan down --retry=10 --refresh=15
    WENT_DOWN=1
else
    say "4/8  Maintenance window skipped (--no-maintenance)"
fi

if [ "$SEED" = 1 ]; then
    say "5/8  Database migrations + seeders (first deploy)"
    php artisan migrate --force
    php artisan db:seed --force
    if grep -qE '^NONDON_ADMIN_PASSWORD=.+' .env; then
        sed -i -E 's/^NONDON_ADMIN_PASSWORD=.*/NONDON_ADMIN_PASSWORD=/' .env
        say "     NONDON_ADMIN_PASSWORD emptied in .env — it was used for the first admin and is never needed again."
    fi
else
    say "5/8  Database migrations"
    php artisan migrate --force
fi

say "6/8  Caches (config, routes, views, events)"
php artisan optimize

say "7/8  OPcache: reloading PHP-FPM so the new code is what gets served"
if [ "$(id -un)" = "root" ]; then SUDO=""; else SUDO="sudo -n"; fi
RELOADED=0
for service in php8.3-fpm php8.4-fpm php8.2-fpm; do
    if systemctl cat "$service" >/dev/null 2>&1 && $SUDO systemctl reload "$service" 2>/dev/null; then
        say "     reloaded $service"
        RELOADED=1
        break
    fi
done
if [ "$RELOADED" = 0 ]; then
    warn "could not reload PHP-FPM (no sudo, or a different service name) — run: sudo systemctl reload php8.3-fpm"
fi

if [ "$WENT_DOWN" = 1 ]; then
    php artisan up
    WENT_DOWN=0
fi

say "8/8  Health check"
sleep 1
if php artisan migrate:status 2>/dev/null | grep -qiE 'pending'; then
    warn "some migrations are still pending — read the output of step 5 again."
fi
HEALTH_URL="$(grep -E '^APP_URL=' .env | cut -d= -f2- | tr -d '"\r')/up"
if command -v curl >/dev/null 2>&1 && curl -fsS --max-time 10 -o /dev/null "$HEALTH_URL"; then
    say "     $HEALTH_URL answered 200"
else
    warn "$HEALTH_URL did not answer 200 from this server — if nginx/HTTPS is not live yet, open it in a browser once it is."
fi

say "Done. Logs: storage/logs/ — no queue worker or cron is needed (the app has no queued jobs or scheduled tasks)."
