# Deployment Guide — Nondon ERP on a VPS
## Nondon — Multi-Branch Women's Dress Retail & Wholesale ERP

**Project:** Nondon
**Version:** 1.0
**Date:** 30 December 2026 (replaces the 24 November design draft)
**Status:** **Runbook — executed end to end.** Every command below was rehearsed on 30 December 2026 in a clean clone against the real production stack (nginx 1.26 → PHP-FPM 8.4 + OPcache → PostgreSQL 17, `composer --no-dev`, cached config/routes/views, `APP_DEBUG=false`, HTTPS): 44 of 44 HTTP checks, a real-browser smoke test (first login → forced password change → dashboard → POS → Shop Guide), and a warm login page in **15 ms** (121 ms without OPcache and caches). Details: `docs/CURRENT-STATUS.md`, same date.

---

## 0. Read this first

**How the app runs in production.** One Ubuntu server, three services that talk to each other over local sockets, no Docker:

```
Internet ──443──▶ nginx ──unix socket──▶ PHP-FPM 8.3 ──▶ PostgreSQL
                   │  (serves CSS/JS/photos itself, caches them forever)
                   └─/livewire, /up, pages → PHP
```

**Three commands do all the work** (written for this project, in `deploy/`):

| When | Command | What it does |
|---|---|---|
| First release | `bash deploy/deploy.sh --assets --seed` | installs PHP packages without the dev tools, builds the frontend, creates the missing folders and the photo link, migrates + seeds, caches config/routes/views |
| Every later release | `git pull && bash deploy/deploy.sh --assets` | same, without seeders, inside a 10-second maintenance window |
| Nightly backup | `nondon-backup` (cron) | dumps the database **and** the uploaded photos/evidence |

**What you do NOT need** (the old draft listed them): no Supervisor/queue workers — the app has no queued jobs; no `cron` for the Laravel scheduler — nothing is scheduled; no Redis; no `nondon:create-admin` command — the seeder creates the admin.

**Never run in production:** `docker-compose.yml` and `docker/init.sh` are the developers' stack (bind-mounted source, root container, debug `.env`, a test database). They are clearly marked as such.

---

## 1. What you need

| Item | Minimum | Recommended |
|---|---|---|
| VPS | 2 vCPU, 4 GB RAM, 40 GB SSD (3–5 branches) | 4 vCPU, 8 GB |
| OS | Ubuntu 24.04 LTS (22.04 also works) | |
| Domain | an A record pointing at the VPS IP | |
| Access | SSH as a user with `sudo` | |
| Software (§2) | nginx, PHP-FPM 8.3, PostgreSQL 15+, Composer 2, Node 20 (asset build), Certbot | |

PHP extensions: `pgsql pdo_pgsql mbstring xml bcmath curl gd zip intl opcache` (the `php8.3-*` packages below cover them).

---

## 2. One-time server setup

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y curl git unzip nginx certbot postgresql
```

### 2.1 PHP 8.3 + OPcache

Ubuntu 24.04 ships PHP 8.3 natively. (On 22.04 add the PPA first: `sudo add-apt-repository ppa:ondrej/php -y && sudo apt update`.)

```bash
sudo apt install -y php8.3-cli php8.3-fpm php8.3-pgsql php8.3-mbstring php8.3-xml \
    php8.3-bcmath php8.3-curl php8.3-gd php8.3-zip php8.3-intl php8.3-opcache
```

Production PHP settings (OPcache on, errors never printed) — as a drop-in, so package upgrades cannot overwrite it:

```bash
sudo cp /var/www/nondon/deploy/php-production.ini /etc/php/8.3/fpm/conf.d/99-nondon.ini   # run after the clone in §4
```

Pool size for a 4 GB server (the Ubuntu default of 5 workers is too few for a busy shop):

```bash
sudo sed -i -E 's/^pm\.max_children = .*/pm.max_children = 20/; s/^pm\.start_servers = .*/pm.start_servers = 4/; s/^pm\.min_spare_servers = .*/pm.min_spare_servers = 2/; s/^pm\.max_spare_servers = .*/pm.max_spare_servers = 6/' /etc/php/8.3/fpm/pool.d/www.conf
sudo systemctl restart php8.3-fpm
```

### 2.2 Composer

```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

### 2.3 Node 20 (only for the frontend build)

```bash
curl -fsSL https://deb.nodesource.com/setup_20.x | sudo -E bash -
sudo apt install -y nodejs
```

*No Node on the server?* Build on your own machine (`npm ci && npm run build`) and upload the `public/build/` folder with the code, then run `deploy.sh` **without** `--assets`.

---

## 3. Database

```bash
sudo -u postgres psql
```

```sql
CREATE USER nondon_app WITH ENCRYPTED PASSWORD 'put-a-strong-password-here';
CREATE DATABASE nondon WITH ENCODING 'UTF8' OWNER nondon_app;
\q
```

PostgreSQL listens on localhost only by default — leave it that way; PHP connects through `127.0.0.1`. Nothing to expose, nothing to open in the firewall.

---

## 4. The code and `.env`

```bash
sudo mkdir -p /var/www && sudo chown $USER:$USER /var/www
git clone https://github.com/sajidchowdhury/nondon.git /var/www/nondon
cd /var/www/nondon
sudo chgrp -R www-data storage bootstrap/cache && chmod -R g+rwX storage bootstrap/cache
```

The empty `storage/` skeleton ships with the repository — a fresh clone boots.

```bash
cp .env.example .env
php artisan key:generate
nano .env
```

`.env.example` already carries the production defaults (`APP_ENV=production`, `APP_DEBUG=false`, daily logs, secure cookies, harmless mail). Change exactly these:

| Key | Set it to |
|---|---|
| `APP_URL` | `https://your-domain.com` (https, no trailing slash) |
| `DB_PASSWORD` | the password from §3 |
| `NONDON_ADMIN_PASSWORD` | a strong private password for the first admin — **first deploy only**; the script empties it by itself after seeding |

Leave `TRUSTED_PROXIES=` empty (nginx talks to PHP directly, so the recorded client IP can never be forged).

Check: `grep -E "^(APP_ENV|APP_DEBUG|APP_URL)=" .env` → `production` / `false` / your domain.

Install the PHP production drop-in (OPcache on, errors never printed) and restart PHP-FPM:

```bash
sudo cp deploy/php-production.ini /etc/php/8.3/fpm/conf.d/99-nondon.ini
sudo systemctl restart php8.3-fpm
php -i | grep -E "opcache.enable|display_errors"      # On / Off
```

---

## 5. nginx + HTTPS

```bash
sudo cp deploy/nginx-nondon.conf /etc/nginx/sites-available/nondon
sudo sed -i 's/nondon.example.com/your-domain.com/g' /etc/nginx/sites-available/nondon
sudo ln -s /etc/nginx/sites-available/nondon /etc/nginx/sites-enabled/nondon
sudo rm -f /etc/nginx/sites-enabled/default
```

**First install — the certificate does not exist yet**, so nginx cannot load the HTTPS block. Issue the certificate over HTTP first (the config already has the `/.well-known/acme-challenge/` location):

```bash
# temporarily keep only the HTTP block
sudo sed -i '/^# --- 2\. HTTPS/,$d' /etc/nginx/sites-available/nondon
sudo nginx -t && sudo systemctl reload nginx
sudo certbot certonly --webroot -w /var/www/html -d your-domain.com --agree-tos -m you@example.com
# now the full file (HTTP → HTTPS redirect + the HTTPS server)
sudo cp deploy/nginx-nondon.conf /etc/nginx/sites-available/nondon
sudo sed -i 's/nondon.example.com/your-domain.com/g' /etc/nginx/sites-available/nondon
sudo nginx -t && sudo systemctl reload nginx
```

Renewals are automatic (certbot's systemd timer; test once with `sudo certbot renew --dry-run`).

What this config does for speed and safety: gzip for text answers; Vite's fingerprinted assets cached **immutable for a year**, uploaded photos for a week (they can be replaced under the same name); `/livewire/*` routed to Laravel (never mistaken for a static file); `.env`-like files, `manifest.json` and stray `*.php` names refused; `server_tokens off`; `X-Frame-Options`, `nosniff`, HSTS — and deliberately **no CSP**, which would break every Livewire/Alpine form (CSRF protection is Laravel's).

---

## 6. First release

```bash
cd /var/www/nondon
bash deploy/deploy.sh --assets --seed
```

You will see, in order: dependencies → frontend build → storage link → maintenance on → migrations → seeders ("Password: the one set in NONDON_ADMIN_PASSWORD") → caches → PHP-FPM reload → health check → live. About a minute on a small VPS.

**Log in immediately** at `https://your-domain.com` as `admin` with the password you chose: the app forces a password change at first login. That closes the only window in which the first admin's password exists at all.

The script refuses to run while `APP_DEBUG=true`, and never runs the seeders again unless you pass `--seed` (a later `--seed` would re-create seed data an admin has deliberately removed).

---

## 7. Later releases

```bash
cd /var/www/nondon
git pull origin main
bash deploy/deploy.sh --assets
```

Clients wait at most 10 seconds (maintenance mode with `retry=10`), then see the new release. Logs land in `storage/logs/laravel-YYYY-MM-DD.log` (14 days kept). Check after every release: `https://your-domain.com/up` → `200`.

---

## 8. Backups

```bash
sudo cp deploy/backup.sh /usr/local/bin/nondon-backup && sudo chmod +x /usr/local/bin/nondon-backup
sudo mkdir -p /var/backups/nondon
sudo crontab -e
```

```
0 2 * * * /usr/local/bin/nondon-backup >> /var/log/nondon-backup.log 2>&1
```

Each night: a PostgreSQL custom-format dump + a tar of `storage/app` (product photos, expense evidence). 30 days kept. Read the DB credentials from `/var/www/nondon/.env` — no password in the script.

**Restore** (documents the real shape of a restore):

```bash
php artisan down
sudo -u postgres psql -c "DROP DATABASE nondon;" -c "CREATE DATABASE nondon OWNER nondon_app;"
# the backup files are root-only (written by cron), and pg_restore needs the password from .env
sudo env PGPASSWORD="$(grep ^DB_PASSWORD= /var/www/nondon/.env | cut -d= -f2-)" \
    pg_restore -U nondon_app -h 127.0.0.1 -d nondon /var/backups/nondon/db_<stamp>.dump
sudo tar -xzf /var/backups/nondon/files_<stamp>.tar.gz -C /var/www/nondon
sudo chgrp -R www-data /var/www/nondon/storage && sudo chmod -R g+rwX /var/www/nondon/storage
php artisan up
```

Do a test restore once a month — a backup nobody ever restored is a hope, not a backup.

---

## 9. Firewall and SSH

```bash
sudo ufw default deny incoming && sudo ufw default allow outgoing
sudo ufw allow ssh && sudo ufw allow 'Nginx Full'
sudo ufw enable
```

- SSH keys only (`PasswordAuthentication no` in `/etc/ssh/sshd_config`), root login off.
- `sudo apt install fail2ban` (protects SSH; the app already locks accounts after 5 failed logins).
- `sudo apt install unattended-upgrades` for security patches.

---

## 10. Is it really in production mode?

| Check | Expected |
|---|---|
| `grep -E "^APP_(ENV|DEBUG)" .env` | `production`, `false` |
| `curl -sI https://your-domain.com/robots.txt` | `200`, no `Set-Cookie` (nginx served it) |
| open `https://your-domain.com/this-page-does-not-exist` | a plain 404 — no file paths, no stack trace |
| a real bug (any page) shows | only **`500 — SERVER ERROR`**; the details are in `storage/logs/laravel-*.log` |
| `ls bootstrap/cache/` | `config.php routes-v7.php` (and friends) present |
| `ls -la public/storage` | a symlink to `../storage/app/public` |
| `php -i \| grep -E "opcache.enable\|display_errors"` | `opcache.enable => On`, `display_errors => Off` |

---

## 11. What changed for production (the audit, 30 December 2026)

The owner asked to remove "error finding mode" and make the project production-ready. Nothing debug-related was installed (no Telescope/Debugbar); the exposure was configuration, and four defects hid behind the Docker dev flow:

| # | Found | Fixed |
|---|---|---|
| 1 | `.env.example` shipped `APP_DEBUG=true`, `APP_ENV=local`, `LOG_LEVEL=debug`, a `mailpit` SMTP host — copied verbatim by `composer` and `docker/init.sh` | Template is production by default; the Docker dev script flips to debug **explicitly**; `deploy.sh` refuses a debug `.env` |
| 2 | `storage/` was not tracked in git (a `.gitignore` negation under an excluded directory) — a fresh clone crashed on the first request | The empty skeleton is committed; a test pins it with `git ls-files` |
| 3 | `php artisan storage:link` was never run — every product photo was a 404 | In `deploy.sh`, in `docker/init.sh`, verified through nginx |
| 4 | `trustProxies('*')` hard-coded — any client could forge the IP in the audit log with an `X-Forwarded-For` header | `config/trustedproxy.php` (`TRUSTED_PROXIES`, empty by default), forged headers proven ignored |
| 5 | First admin had a public default password | `NONDON_ADMIN_PASSWORD` for the first seed; the script empties it; forced change at first login |
| 6 | Generated URLs followed the request's `Host` header | `APP_URL` is pinned in `AppServiceProvider` |
| 7 | No favicon/robots — each new tab cost Laravel a 404 render | `favicon.ico/.svg`, `robots.txt`, `noindex` meta in all three layouts |
| 8 | Docker `php.ini` printed raw PHP errors into responses | `display_errors = Off` (dev and prod) |
| 9 | Deployment doc prescribed commands that do not exist and a CSP that breaks Livewire | This runbook |

Performance, measured on the same stack: **15 ms** login page with OPcache + caches, 21 ms with OPcache only, **121 ms** with neither — the two settings in `deploy/php-production.ini` and `php artisan optimize` (inside `deploy.sh`) are the whole difference.

---

## 12. Troubleshooting

| Symptom | Cause → fix |
|---|---|
| White page / "500" right after deploy, log says `file_put_contents(.../storage/framework/...)` | PHP-FPM cannot write → `sudo chgrp -R www-data storage bootstrap/cache && sudo chmod -R g+rwX storage bootstrap/cache` (deploy.sh does this too) |
| Page loads without styling | assets not built → `bash deploy/deploy.sh --assets` (or upload `public/build/`) |
| Login keeps returning to the login page over plain http | `SESSION_SECURE_COOKIE=true` needs HTTPS → use `https://` (and the certificate from §5) |
| Product photos show as broken images | `public/storage` link missing → `php artisan storage:link` (deploy.sh step 3) |
| "This page has expired" on every form | `APP_URL` differs from the address in the browser (scheme or domain) → make them identical, rerun `deploy.sh` |
| 502 Bad Gateway | PHP-FPM down or socket name differs → `ls /run/php/`, adjust `fastcgi_pass` in the nginx site |
| Old code still served after a manual edit | OPcache revalidates within a minute; force it → `sudo systemctl reload php8.3-fpm` |
| deploy.sh stops at the health check | usually the certificate/HTTPS is not live yet (first install) — finish §5, rerun |

---

## 13. Rollback

```bash
cd /var/www/nondon
git log --oneline -5                # find the last good release
git checkout <commit>
bash deploy/deploy.sh               # --assets if the frontend changed too
```

If the release also ran a migration, rolling the code back without the database is only safe for additive migrations (every migration in this project so far is additive); otherwise restore last night's backup (§8).

---

*End of Deployment Guide*
