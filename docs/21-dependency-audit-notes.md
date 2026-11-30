# Dependency Audit Notes — 2026-11-30

Scope: `npm audit` (JS build toolchain) and `composer audit` (PHP dependencies).
Docker Compose service names, ports, DB credentials, and migration/seed order are
unaffected by everything below.

## 1. npm audit — RESOLVED

### Before

```
2 vulnerabilities (1 moderate, 1 high)

esbuild  <=0.24.2   (moderate)
  GHSA-67mh-4wv8-2f99 — esbuild enables any website to send any requests to the
  development server and read the response
  node_modules/esbuild 0.21.5

vite  <=6.4.3       (high)
  Depends on vulnerable versions of esbuild
  node_modules/vite 5.4.21
```

Both advisories live in **devDependencies** (build-time tooling only — Vite/esbuild
never ship to production; `vite build` output is static assets). The esbuild issue
(GHSA-67mh-4wv8-2f99) only affects a running dev server reachable by a malicious
website, i.e. `npm run dev` sessions.

### Fix applied (cheap, verified)

`vite ^5.4.11` -> `vite ^6.4.6` in `package.json` (single dependency bump, which
pulls `esbuild 0.25.12` transitively):

- `laravel-vite-plugin@1.1.1` declares peer support for `vite ^5.0.0 || ^6.0.0` — no
  plugin change needed.
- Vite 6 engines: `^18.0.0 || ^20.0.0 || >=22.0.0` — the `node:20-alpine` service in
  `docker-compose.yml` is supported.
- `npm run build` re-run against the repo: `vite v6.4.6` transforms 61 modules and
  emits `public/build/manifest.json` + assets successfully; the manifest structure
  consumed by the Blade `@vite` directive is unchanged.
- `npm audit` after the bump: **0 vulnerabilities**.

### After

```
found 0 vulnerabilities
```

## 2. composer audit — DEFERRED (documented, not silently ignored)

```
Found 5 security vulnerability advisories affecting 1 package:
laravel/framework v11.57.2

| Severity | Advisory               | Title                                     | Fixed in        |
|----------|------------------------|-------------------------------------------|-----------------|
| low      | GHSA-63hm-g96r-2m2q    | Task Output Injection - Concurrency Process | >=12.71.0     |
| low      | GHSA-jh5r-qr3c-85q8    | XSS in Debug Page Information               | >=12.69.0     |
| medium   | GHSA-crmm-hgp2-wgrp    | Temporary Signed URL Path Confusion         | >=12.61.1     |
| high     | GHSA-5vg9-5847-vvmq    | CRLF injection in default email rule        | >=12.60.0     |
| high     | GHSA-5vg9-5847-vvmq    | (duplicate entry from packagist/advisory feed) |            |
```

### Why deferred

- Every fix line requires **Laravel 12.x** (or 13.x). The project is on Laravel 11
  (`composer.json`: `laravel/framework ^11.31`); upgrading majors is a framework
  migration project (Laravel 11 -> 12 changes, full regression of 1500+ Pest tests),
  not repo hygiene. It is deliberately out of scope for this change set and should
  be planned as its own Phase task.
- Risk assessment for the interim:
  - *XSS in Debug Page Information* (low): only exploitable with `APP_DEBUG=true`
    (dev-only; production `.env` uses `APP_DEBUG=false`).
  - *Task Output Injection* (low): affects console task output rendering in
    concurrency scenarios, not HTTP request handling.
  - *Temporary Signed URL Path Confusion* (medium): relevant only to routes using
    `signed`/`signed:relative` middleware; audit usages before upgrading.
  - *CRLF injection in `email` rule* (high): the validation `email` rule may accept
    CRLF sequences; user-facing forms using `email` validation should be reviewed.
    Mitigation: Laravel's validation runs before persistence and no notification
    addressing is built from raw `email`-validated input in this codebase — to be
    re-verified during the Laravel 12 upgrade.

### What WAS fixed for composer

`composer.lock` was out of sync with `composer.json` (warning on every
`composer install`). Resynced with `composer update --lock --no-install --no-scripts`
(Composer 2.11.3): dependency versions unchanged, only `content-hash` rewritten.
`composer install --dry-run` no longer warns.
