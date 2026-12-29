<?php

use App\Modules\Identity\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\BranchSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
|--------------------------------------------------------------------------
| Production readiness (owner request, 2026-12-29)
|--------------------------------------------------------------------------
|
| "check the full project and if there any laravel error finding mode …
| remove this, we are going to upload the software into vps … make sure all
| good to go to production phase". The audit behind these tests found four
| ways a fresh server lands in the wrong state, each one invisible from the
| Docker dev flow:
|
|   1. .env.example shipped APP_DEBUG=true / APP_ENV=local — and both
|      composer and docker/init.sh copy that file verbatim;
|   2. storage/ was never tracked in git (the .gitignore negation sat under
|      an excluded directory) — a fresh clone has no storage/ and crashes;
|   3. php artisan storage:link was never run anywhere — every product photo
|      (Product::imageUrl → /storage/…) was a 404;
|   4. trustProxies('*') was hard-coded — any client could forge the IP the
|      audit log and login attempts record with an X-Forwarded-For header.
|
| These tests pin the fixes. The full-stack proof (nginx + PHP-FPM + OPcache,
| --no-dev vendor, cached config/routes/views, real browser) is recorded in
| docs/CURRENT-STATUS.md for the same date.
*/

const PROD_KEEP_FILES = [
    'storage/app/evidence/.gitkeep',
    'storage/app/private/.gitkeep',
    'storage/app/public/.gitkeep',
    'storage/framework/cache/.gitkeep',
    'storage/framework/cache/data/.gitkeep',
    'storage/framework/sessions/.gitkeep',
    'storage/framework/views/.gitkeep',
    'storage/logs/.gitkeep',
];

function envExampleValue(string $key): ?string
{
    preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', (string) file_get_contents(base_path('.env.example')), $m);

    return $m ? trim($m[1], " \t\r\"'") : null;
}

function loginAttemptIps(): array
{
    return array_column(DB::table('login_attempts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'ip_address');
}

describe('the environment template is production-safe by default', function () {
    it('ships debug OFF, production, daily logs, harmless mail, secure cookies — and no mailpit', function () {
        expect(envExampleValue('APP_ENV'))->toBe('production')
            ->and(envExampleValue('APP_DEBUG'))->toBe('false')
            ->and(envExampleValue('LOG_STACK'))->toBe('daily')
            ->and(envExampleValue('MAIL_MAILER'))->toBe('log')
            ->and(envExampleValue('SESSION_SECURE_COOKIE'))->toBe('true');

        expect(envExampleValue('TRUSTED_PROXIES'))->toBe('', 'empty by default — trust nobody')
            ->and(envExampleValue('NONDON_ADMIN_PASSWORD'))->toBe('', 'empty by default — the documented default + forced change');

        expect(file_get_contents(base_path('.env.example')))->not->toContain('mailpit');
    });

    it('tells a developer which keys to flip for local work', function () {
        expect(file_get_contents(base_path('.env.example')))->toContain('APP_ENV=local')
            ->toContain('APP_DEBUG=true');
    });

    it('the Docker dev stack switches to debug mode EXPLICITLY, and never prints raw PHP errors', function () {
        $init = file_get_contents(base_path('docker/init.sh'));

        expect($init)->toContain('APP_ENV=local')
            ->toContain('APP_DEBUG=true')
            ->toContain('storage:link');

        expect(file_get_contents(base_path('docker/php/php.ini')))->toContain('display_errors = Off');
        expect(file_get_contents(base_path('docker-compose.yml')))->toContain('127.0.0.1:5433:5432');
    });
});

describe('a fresh clone boots — the storage skeleton ships with the repo', function () {
    it('has every directory Laravel needs, with its .gitkeep', function () {
        foreach (PROD_KEEP_FILES as $path) {
            expect(is_dir(dirname(base_path($path))))->toBeTrue($path)
                ->and(file_exists(base_path($path)))->toBeTrue($path);
        }
    });

    it('is TRACKED by git (not just present on this machine)', function () {
        exec('cd '.escapeshellarg(base_path()).' && git ls-files storage/ 2>/dev/null', $out, $code);

        expect($code)->toBe(0);
        sort($out);
        expect($out)->toBe(PROD_KEEP_FILES);
    })->skip(! is_dir(dirname(__DIR__, 3).'/.git') || ! function_exists('exec'), 'no git checkout here');
});

describe('the client IP cannot be forged — trusted proxies are configured, not assumed', function () {
    beforeEach(function () {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(BranchSeeder::class);

        $this->user = User::factory()->create([
            'username' => 'proxyprobe',
            'password_hash' => Hash::make('password123'),
        ]);
        $this->user->assignRole('salesperson');
    });

    it('ignores X-Forwarded-For unless a proxy is configured — the audit trail keeps the socket address', function () {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->post('/login', ['username' => 'proxyprobe', 'password' => 'wrong-password']);

        expect(loginAttemptIps())->toBe(['198.51.100.7']);
    });

    it('honours the header only from a listed proxy', function () {
        config(['trustedproxy.proxies' => '10.0.0.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->post('/login', ['username' => 'proxyprobe', 'password' => 'wrong-password']);

        expect(loginAttemptIps())->toBe(['198.51.100.7'], 'not from the proxy — still ignored');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->post('/login', ['username' => 'proxyprobe', 'password' => 'wrong-password']);

        expect(loginAttemptIps())->toBe(['198.51.100.7', '203.0.113.9']);
    });

    it('"*" is still available for the container setup where only nginx can reach PHP-FPM', function () {
        config(['trustedproxy.proxies' => '*']);

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->post('/login', ['username' => 'proxyprobe', 'password' => 'wrong-password']);

        expect(loginAttemptIps())->toBe(['203.0.113.9']);
    });

    it('bootstrap/app.php no longer calls trustProxies() — the config file owns the list', function () {
        expect(file_get_contents(base_path('bootstrap/app.php')))->not->toContain('->trustProxies(')
            ->and(file_exists(base_path('config/trustedproxy.php')))->toBeTrue();
    });
});

describe('generated URLs belong to APP_URL', function () {
    it('follow APP_URL even when the request carries a forged Host header', function () {
        // APP_URL is http://localhost under phpunit.xml.
        $this->withServerVariables(['HTTP_HOST' => 'evil.example.net', 'SERVER_NAME' => 'evil.example.net'])
            ->get('/login')->assertOk();

        expect(url('probe'))->toBe('http://localhost/probe')
            ->and(asset('favicon.ico'))->toBe('http://localhost/favicon.ico')
            ->and(route('login'))->toBe('http://localhost/login');
    });
});

describe('the first admin never needs a public password', function () {
    beforeEach(function () {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(BranchSeeder::class);
    });

    it('uses NONDON_ADMIN_PASSWORD when it is set, and still forces a change at first login', function () {
        config(['nondon.seed_admin_password' => 'Private-First-Password-9!']);

        $this->seed(AdminUserSeeder::class);

        $admin = User::where('username', 'admin')->firstOrFail();

        expect(Hash::check('Private-First-Password-9!', $admin->password_hash))->toBeTrue()
            ->and(Hash::check('Nondon@2025', $admin->password_hash))->toBeFalse()
            ->and($admin->force_password_change)->toBeTrue()
            ->and($admin->hasRole('main_branch_admin'))->toBeTrue();
    });

    it('falls back to the documented default when it is empty', function () {
        config(['nondon.seed_admin_password' => null]);

        $this->seed(AdminUserSeeder::class);

        $admin = User::where('username', 'admin')->firstOrFail();

        expect(Hash::check('Nondon@2025', $admin->password_hash))->toBeTrue()
            ->and($admin->force_password_change)->toBeTrue();
    });
});

describe('static files are served without waking Laravel', function () {
    it('ships a favicon (ico + svg) and a robots.txt that keeps search engines out', function () {
        $ico = file_get_contents(public_path('favicon.ico'));

        expect(substr($ico, 0, 4))->toBe("\x00\x00\x01\x00", 'ICO header')
            ->and(substr_count($ico, "\x89PNG\r\n\x1a\n"))->toBe(2, 'two PNG frames: 16 and 32 px');

        $svg = file_get_contents(public_path('favicon.svg'));
        expect($svg)->toContain('<svg')->toContain('#16a34a');

        expect(file_get_contents(public_path('robots.txt')))->toContain('Disallow: /');
    });

    it('every layout declares the icon and refuses indexing — the login page included', function () {
        foreach (['app', 'auth', 'print'] as $layout) {
            $source = file_get_contents(resource_path("views/layouts/{$layout}.blade.php"));

            expect($source)->toContain("asset('favicon.ico')")->toContain("asset('favicon.svg')");
        }

        $this->get(route('login'))->assertOk()
            ->assertSee('rel="icon"', false)
            ->assertSee('name="robots" content="noindex, nofollow"', false);
    });

    it('both health endpoints answer — /up for the deploy script, /api/v1/health for monitoring', function () {
        $this->get('/up')->assertOk();

        $this->get('/api/v1/health')->assertOk()->assertJson(['status' => 'healthy']);
    });
});

describe('the deploy kit', function () {
    it('deploy.sh is valid bash and refuses a debug .env', function () {
        exec('bash -n '.escapeshellarg(base_path('deploy/deploy.sh')).' 2>&1', $out, $code);

        expect($code)->toBe(0, implode(' ', $out));

        $script = file_get_contents(base_path('deploy/deploy.sh'));

        expect($script)->toContain('APP_DEBUG=true in .env')
            ->toContain('--no-dev')
            ->toContain('storage:link')
            ->toContain('artisan optimize')
            ->toContain('artisan migrate --force')
            // --seed: seeders run BEFORE the caches are built, and the one-time admin
            // password is emptied by the script itself so it never reaches config.php.
            ->and(strpos($script, 'db:seed --force'))->toBeLessThan(strpos($script, 'artisan optimize'))
            ->and($script)->toContain('s/^NONDON_ADMIN_PASSWORD=.*/NONDON_ADMIN_PASSWORD=/');
    });

    it('nginx config: Livewire routes pass through, uploads are linked, no CSP that breaks Alpine', function () {
        $conf = file_get_contents(base_path('deploy/nginx-nondon.conf'));

        expect($conf)->toContain('location ^~ /livewire/')
            ->toContain('location ^~ /storage/')
            ->toContain('try_files $uri =404;')
            ->toContain('gzip on;')
            ->toContain('server_tokens off;')
            ->not->toContain('Content-Security-Policy', 'Livewire + Alpine need runtime evaluation; CSRF is Laravel\'s');
    });

    it('php-production.ini: OPcache on, errors never printed', function () {
        $ini = file_get_contents(base_path('deploy/php-production.ini'));

        expect($ini)->toContain('opcache.enable = 1')
            ->toContain('display_errors = Off')
            ->toContain('expose_php = Off');
    });

    it('backup.sh backs up the uploads too, and is valid bash', function () {
        exec('bash -n '.escapeshellarg(base_path('deploy/backup.sh')).' 2>&1', $out, $code);

        expect($code)->toBe(0, implode(' ', $out))
            ->and(file_get_contents(base_path('deploy/backup.sh')))->toContain('storage/app');
    });
});
