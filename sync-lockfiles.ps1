# Nondon ERP - Lockfile Sync (Windows PowerShell 5.1)
# Compatible with Windows PowerShell 5.1 (not just PowerShell 7+)
# Usage: .\sync-lockfiles.ps1
#
# Regenerates BOTH lock files inside the project's Docker services so they are
# byte-faithful to real tool output (never hand-edit a lock file):
#   composer.lock      <- composer update --lock --no-install --no-scripts (app service)
#   package-lock.json  <- npm install --package-lock-only (node service)
#
# Both commands resolve against the committed manifests. They do NOT upgrade
# locked versions beyond their constraints:
#   - composer reports "Nothing to modify in lock file" and rewrites the
#     content-hash (expected: 75c3076797b736c381085bfec42b0f09).
#   - npm refreshes package-lock.json to match package.json (vite ^6.4.6).
#
# After the script prints SUCCESS, commit the updated lock files:
#   git add composer.lock package-lock.json
#   git commit -m "chore(deps): resync composer.lock + package-lock.json"

$ErrorActionPreference = 'Continue'

Write-Host ""
Write-Host "==========================================" -ForegroundColor Cyan
Write-Host "  Nondon ERP - Lockfile Sync" -ForegroundColor Cyan
Write-Host "==========================================" -ForegroundColor Cyan
Write-Host ""

# ----------------------------------------------------------
# Check 1: Verify Docker Desktop is running
# ----------------------------------------------------------
Write-Host "[Check] Verifying Docker Desktop is running..." -ForegroundColor Yellow
docker info > $null 2>&1
if ($LASTEXITCODE -ne 0) {
    Write-Host "  ERROR: Docker Desktop is not running." -ForegroundColor Red
    Write-Host "  Start Docker Desktop, run .\setup.ps1, then run this script." -ForegroundColor Red
    exit 1
}
Write-Host "  Docker is running." -ForegroundColor Green
Write-Host ""

# ----------------------------------------------------------
# Check 2: Verify the app container exists and is running
# ----------------------------------------------------------
Write-Host "[Check] Verifying nondon-app container..." -ForegroundColor Yellow
$appRunning = docker inspect -f '{{.State.Running}}' nondon-app 2>&1
if ($LASTEXITCODE -ne 0 -or $appRunning -ne 'true') {
    Write-Host "  ERROR: nondon-app container is not running." -ForegroundColor Red
    Write-Host "  Run setup first: .\setup.ps1" -ForegroundColor Yellow
    exit 1
}
Write-Host "  nondon-app is running." -ForegroundColor Green
Write-Host ""

# ----------------------------------------------------------
# Step 1: Resync composer.lock (app service)
# ----------------------------------------------------------
# --lock: rewrite the lock metadata (content-hash) against the current
# composer.json without changing any locked dependency version.
# --no-install: never touch vendor/. --no-scripts: no artisan hooks.
Write-Host "[1/2] Resyncing composer.lock (composer update --lock)..." -ForegroundColor Yellow
docker compose exec -T app composer update --lock --no-install --no-scripts
if ($LASTEXITCODE -ne 0) {
    Write-Host "  ERROR: composer update --lock failed (exit code: $LASTEXITCODE)." -ForegroundColor Red
    exit 1
}
Write-Host ""

# ----------------------------------------------------------
# Step 2: Regenerate package-lock.json (node service)
# ----------------------------------------------------------
# Lock-only refresh: resolves package.json against the registry and rewrites
# package-lock.json WITHOUT installing node_modules or building assets.
Write-Host "[2/2] Regenerating package-lock.json (npm install --package-lock-only)..." -ForegroundColor Yellow
docker compose run --rm --no-deps node sh -c 'npm install --package-lock-only --no-audit --no-fund'
if ($LASTEXITCODE -ne 0) {
    Write-Host "  ERROR: npm install --package-lock-only failed (exit code: $LASTEXITCODE)." -ForegroundColor Red
    exit 1
}
Write-Host ""

# ----------------------------------------------------------
# Step 3: Report what changed and how to commit
# ----------------------------------------------------------
Write-Host "==========================================" -ForegroundColor Cyan
Write-Host "  Lockfile sync complete!" -ForegroundColor Green
Write-Host "==========================================" -ForegroundColor Cyan
Write-Host ""
Write-Host "  Verify, then commit:" -ForegroundColor White
Write-Host "    git diff --stat composer.lock package-lock.json" -ForegroundColor White
Write-Host ""
Write-Host "    composer.lock: content-hash must now read" -ForegroundColor White
Write-Host "      75c3076797b736c381085bfec42b0f09" -ForegroundColor White
Write-Host "      (check: Select-String -Pattern content-hash -Path composer.lock)" -ForegroundColor White
Write-Host ""
Write-Host "    package-lock.json: npm audit must report 0 vulnerabilities" -ForegroundColor White
Write-Host ""
Write-Host "    git add composer.lock package-lock.json" -ForegroundColor White
Write-Host "    git commit -m ""chore(deps): resync composer.lock + package-lock.json""" -ForegroundColor White
Write-Host ""
