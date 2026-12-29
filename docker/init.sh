#!/bin/bash
# Nondon ERP - Docker initialization script
# Runs inside the app container to set up the Laravel application
# Safe to rerun — all operations are idempotent

set -e

echo "=========================================="
echo "  Nondon ERP - Docker Application Setup"
echo "=========================================="
echo ""

# Step 0: Ensure required directories exist and are writable
echo "[0/9] Ensuring directories exist..."
mkdir -p bootstrap/cache
mkdir -p storage/app
mkdir -p storage/framework/cache/data
mkdir -p storage/framework/sessions
mkdir -p storage/framework/views
mkdir -p storage/logs
chmod -R 777 bootstrap/cache storage
echo "      Done."

# Step 0b: Ensure test database exists (separate from development database)
echo "[0b/9] Ensuring test database (nondon_test) exists..."
php -r "
\$pdo = new PDO('pgsql:host=db;port=5432;dbname=nondon', 'nondon_app', 'secret');
\$result = \$pdo->query("SELECT 1 FROM pg_database WHERE datname = 'nondon_test'");
if (\$result->fetchColumn() === false) {
    \$pdo->exec('CREATE DATABASE nondon_test');
    \$pdo->exec('GRANT ALL PRIVILEGES ON DATABASE nondon_test TO nondon_app');
    echo 'Created nondon_test database.';
} else {
    echo 'nondon_test database already exists.';
}
" 2>/dev/null || echo "Could not create test database (will be created by Docker init script on fresh volume)."
echo "      Done."

# Step 1: Create .env if it does not exist
if [ ! -f ".env" ]; then
    echo "[1/9] Creating .env from .env.example..."
    cp .env.example .env
    # Only DB_HOST needs changing for Docker (container name, not localhost)
    sed -i 's/DB_HOST=127.0.0.1/DB_HOST=db/' .env
    # .env.example carries PRODUCTION defaults (debug off, daily logs, secure
    # cookies). docker-compose.yml is the DEVELOPMENT stack, so switch the
    # few keys a developer needs — error pages on, session cookie over http.
    sed -i 's/^APP_ENV=production/APP_ENV=local/' .env
    sed -i 's/^APP_DEBUG=false/APP_DEBUG=true/' .env
    sed -i 's/^LOG_LEVEL=warning/LOG_LEVEL=debug/' .env
    sed -i 's/^SESSION_SECURE_COOKIE=true/SESSION_SECURE_COOKIE=false/' .env
    echo "      Done. .env created with Docker development settings (APP_ENV=local, DB_HOST=db)."
else
    echo "[1/9] .env already exists. Verifying DB_HOST..."
    # Ensure DB_HOST points to the db container
    if grep -q "DB_HOST=127.0.0.1" .env; then
        sed -i 's/DB_HOST=127.0.0.1/DB_HOST=db/' .env
        echo "      Fixed: DB_HOST updated to 'db'."
    else
        echo "      OK: DB_HOST already set correctly."
    fi
fi

# Step 2: Install PHP dependencies
echo "[2/9] Installing PHP dependencies (composer install)..."
composer install --no-interaction --prefer-dist --optimize-autoloader
echo "      Done."

# Step 3: Generate application key (only if not set)
echo "[3/9] Generating application key..."
# Check the APP_KEY value directly — a bare `grep -q | grep -v` pipeline is
# always false (grep -q produces no output), which made the skip/generate
# decision unreliable. Value-based check handles both "APP_KEY=" and missing key.
# Strip CR and whitespace: on Windows checkouts the file may use CRLF endings,
# and a trailing \r would make an EMPTY key look non-empty ("already set"),
# silently skipping key:generate.
APP_KEY_VALUE=$(grep "^APP_KEY=" .env | cut -d'=' -f2 | tr -d '\r[:space:]')
if [ -z "$APP_KEY_VALUE" ]; then
    php artisan key:generate --force
    echo "      Done."
else
    echo "      Skipped: APP_KEY already set."
fi

# Step 4: Verify the Spatie permission tables migration is present.
# The CREATE migration for the five Spatie tables is COMMITTED in the
# repository (2026_12_26_000001_create_spatie_permission_tables.php) — it is
# never published at runtime. A previous version of this script ran
# `vendor:publish --tag="permission-migrations"` on every run, stamping a
# freshly dated stub into database/migrations. That runtime copy was never
# committed, so fresh clones/rebuilt containers had NO create migration at
# all: the tables were never created, seeding failed with SQLSTATE[42P01]
# ("relation permissions does not exist") and the admin account was never
# initialized. Publishing at runtime is intentionally gone.
echo "[4/9] Verifying Spatie permission tables migration..."
if compgen -G "database/migrations/*create_spatie_permission_tables*" > /dev/null || \
   compgen -G "database/migrations/*create_permission_tables*" > /dev/null; then
    echo "      OK: committed permission tables migration found."
else
    echo "      WARNING: no create-permission-tables migration in database/migrations."
    echo "      The repository checkout looks incomplete — do NOT publish at runtime."
    echo "      Re-checkout the repository (git status / git checkout main) and retry."
fi

# Step 5: Run database migrations
echo "[5/9] Running database migrations..."
php artisan migrate --force
echo "      Done."

# Note: 2026_12_26_000001_create_spatie_permission_tables.php creates the five
# Spatie tables (with the application's custom columns baked in) and
# 9999_12_31_235959_add_display_columns_to_spatie_tables.php patches columns on
# tables created earlier by an older runtime stub. Both run automatically as
# part of migrate. No manual ALTER TABLE needed.

# Step 6: Run database seeders (idempotent — uses firstOrCreate)
echo "[6/9] Running database seeders..."
php artisan db:seed --force
echo "      Done."

# Step 7: Public disk link — product photos live on storage/app/public and
# are served from /storage/... (Product::imageUrl). Without this link every
# product photo is a 404. storage:link refuses to overwrite an existing link,
# so the "already linked" case is a success here too.
echo "[7/9] Linking public storage (product photos)..."
if [ -L "public/storage" ]; then
    echo "      OK: public/storage link already exists."
else
    php artisan storage:link && echo "      Done." || echo "      WARNING: storage:link failed — product photos will not display."
fi

# Step 8: Clear stale caches (safe to rerun)
echo "[8/9] Clearing caches..."
php artisan config:clear 2>/dev/null || true
php artisan route:clear 2>/dev/null || true
php artisan cache:clear 2>/dev/null || true
php artisan view:clear 2>/dev/null || true
echo "      Done."

echo ""
echo "=========================================="
echo "  Application Setup Complete!"
echo "=========================================="
echo ""
echo "  Default admin credentials:"
echo "    Username: admin"
echo "    Password: Nondon@2025"
echo ""
echo "  Application URL: http://localhost:8080"
echo ""
echo "=========================================="
