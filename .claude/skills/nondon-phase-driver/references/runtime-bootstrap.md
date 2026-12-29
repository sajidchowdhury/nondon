# Bootstrapping a PHP + PostgreSQL runtime in a sandbox

Why this exists: the gate and every tracked session need the Pest suite, and most agent sandboxes
ship with neither PHP nor PostgreSQL (`status.sh` prints `NO PHP RUNNER`). Earlier sessions on this
project built a *userspace* runtime and recorded how (the gate `docs/26` §0 and the
"Userspace runtime is REBUILDABLE" debt note in CURRENT-STATUS). This is that recipe in order, with
the project's own numbers. It takes a while; do it once per sandbox and reuse it for every session.

## What must exist

- **PHP ≥ 8.3 CLI** with the Dockerfile's extension list: `pdo_pgsql`, `pgsql`, `mbstring`, `xml`,
  `bcmath`, `gd` **built with `--with-freetype --with-jpeg`** (without jpeg every evidence-upload
  test fails with "imagejpeg function is not defined" — the recorded Docker-run fallout), `zip`,
  `intl`, `pcntl`, `opcache`. The suite never uses SQLite.
- **Composer 2** (`composer` or `composer.phar`).
- **PostgreSQL 15+** *server binaries you can run as your own user* (`initdb`, `pg_ctl`, `psql`).
- **Node 20+** for `npm run build` (usually already present).
- The full suite needs ~8–9 minutes and more than the 128M CLI default (`memory_limit=1G`).

## Steps (everything under one runtime directory, e.g. `/tmp/nondon-runtime` — sandboxes recycle)

1. **PHP.** The recorded build was a *static-php-cli* PHP 8.4 placed at
   `<runtime>/php/php`. Fetch a static CLI build whose extension list covers the set above
   (the project's releases page lists per-extension builds), `chmod +x` it, and put it on `PATH`.
   If a package manager is available, distro packages work too — check `php -m` against the list.
2. **Composer.** Fetch `composer.phar` from the official installer, put it under `<runtime>/`.
3. **PostgreSQL.** Fetch portable server binaries (the project used embedded-postgres binaries,
   v17) into `<runtime>/pg`, then as your own user:
   `initdb -D <runtime>/pgdata -U nondon_app --auth=trust` and
   `pg_ctl -D <runtime>/pgdata -o "-p 5433 -k <runtime>" -l <runtime>/pg.log start`.
   5433 is the project's customary port (the compose stack publishes the same).
4. **Database + roles** — the compose stack's `docker/db/init-test-db.sql`, by hand:
   `CREATE USER nondon_app; CREATE DATABASE nondon_test OWNER nondon_app GRANT ALL PRIVILEGES ON DATABASE
   nondon_test TO nondon_app;` plus a `nondon` database if you will do browser work. Then the
   recorded TZ-parity step: `ALTER DATABASE nondon_test SET timezone TO 'Asia/Dhaka';` (the app's
   time zone — the `reported_at` skew debt came from a DB-clock/app-TZ mismatch).
5. **Dependencies.** `composer install --no-interaction --prefer-dist` and `npm ci` in the repo.
   Note the recorded lockfile debt: a fresh clone's `composer install` failed until the owner ran
   `composer update` — if install fails on the lock, that is the known debt, not your environment.
6. **Run-time environment file — outside the repo.** `evidence.sh` sources
   `${NONDON_RUNTIME_ENV:-$HOME/.nondon-runtime.env}` if it exists. Put there:
   `export PATH=<runtime>/php:$PATH`, `export DB_HOST=127.0.0.1 DB_PORT=5433`,
   `export APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"`.
   `phpunit.xml` pins `DB_HOST=db` for Docker; shell exports win over it (PHPUnit does not force
   its `<env>` values), which is exactly how the recorded runs reached `127.0.0.1:5433`.
   `APP_KEY` lives ONLY here — never in `.env.testing`, never committed (docs/26 §0).
7. **Migrate the test DB**: `php artisan migrate:fresh --env=testing --force --database=pgsql`
   (expect the full module-migration set; 52 at the Phase 7 gate, more now) — or let the suite's
   `RefreshDatabase` do it on the first run.
8. **Prove it**: `bash scripts/evidence.sh` → the EVIDENCE block. Compare to the recorded close
   (EXACT match = a trustworthy baseline; any drift gets investigated before a gate can pass).

## Operating notes recorded by earlier sessions

- Never run two Pest processes against `nondon_test` concurrently (`evidence.sh` refuses).
- A full Pest run consumes the seeded data (`RefreshDatabase`); re-seed (`php artisan db:seed
  --env=testing`) before any browser evidence work.
- `php artisan serve` strips env vars except its passthrough list (drops `PHPRC`) — a PHP whose
  extensions are ini-driven must be run as `php -S 127.0.0.1:8000 -t public` directly.
- Programs in this sandbox die with the session and the sandbox may be recycled: keep the runtime
  under `/tmp`, keep the env file under `$HOME`, and expect to redo steps 1–3 and 7 next time.
- `APP_KEY` differs per sandbox — cookies/sessions do not survive a rebuild; nothing in the repo
  depends on it.

## Alternatives

- **The owner's machine** (`docker compose up -d app web db`, `docker compose exec app php artisan
  test`) is the canonical environment (README "Option A"); its numbers are the baseline the gate
  compares against. If a sandbox runtime is impractical, author there (§8 of
  `session-execution.md`) and leave the suite to the owner-side protocol.
- **WSL2 / native Linux** for the owner: the Windows mount is the render-overhead source in the two
  docs/06 render budgets (order list / returns list ≈ 400 ms vs < 200 ms); every DB-side budget
  passes under Docker Desktop. Any budget change goes through the documented process, never silently.
