<?php

/*
|--------------------------------------------------------------------------
| Trusted proxies
|--------------------------------------------------------------------------
|
| ONLY the proxies named here may set X-Forwarded-* headers. With this empty
| the client IP the app records (audit log, login attempts, last-login IP)
| is the address PHP actually received the request from, so it cannot be
| forged by a header anyone can type into curl.
|
| Set it when something sits between the internet and PHP: a load balancer,
| a CDN (Cloudflare's published ranges), or nginx in another container. A
| comma-separated list of IPs or CIDR ranges; "*" trusts the immediate
| caller — fine as long as ONLY your proxy can reach PHP-FPM.
|
| Read at REQUEST time by Illuminate\Http\Middleware\TrustProxies, so it is
| safe under `config:cache` (unlike env() calls outside config files).
|
*/

return [

    'proxies' => env('TRUSTED_PROXIES') ?: null,

];
