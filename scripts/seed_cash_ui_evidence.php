<?php

/**
 * Session 6.7 — browser-evidence fixtures for the Cash UI (the scope-G/H
 * pattern): seeds the app DB and creates known users + a realistic cash
 * state through the REAL services. Run via `php scripts/...` with the app
 * env (APP_KEY + DB_* exported). Never committed data: this is the
 * sandbox's local `nondon` database.
 */

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

foreach ([RolePermissionSeeder::class, BranchSeeder::class, FiscalYearSeeder::class, PaymentMethodsSeeder::class] as $seeder) {
    Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
}

$branch = Branch::where('code', 'B1')->first();

$make = function (string $username, string $name, string $role, ?Branch $b) {
    $user = User::factory()->create([
        'username' => $username,
        'full_name' => $name,
        'assigned_branch_id' => $b?->id,
        'password_hash' => bcrypt('Cash#2026'),
        'force_password_change' => false,
        'is_active' => true,
    ]);
    $user->assignRole($role);

    return $user->fresh();
};

$admin = $make('cashadmin', 'Cash Admin', 'main_branch_admin', Branch::where('type', 'main')->first());
$supervisor = $make('cashsup', 'Rafiq Ahmed (Supervisor)', 'branch_supervisor', $branch);
$salesperson = $make('cashsale', 'Mita Akter (Salesperson)', 'salesperson', $branch);

$ledger = app(CashLedgerService::class);

// The salesperson collected cash (an opening balance stands in for the
// day's collections) and handed part of it over: one matched, one
// mismatched, one pending.
$account = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));
DB::transaction(fn () => $ledger->post($account, 'opening_balance', 6000, null, null, $admin, 'Day collections'));

$handovers = app(CashHandoverService::class);
$matched = $handovers->initiate($salesperson->fresh(), $supervisor->fresh(), 2000, 'Morning handover');
$handovers->receive($matched->fresh(), $supervisor->fresh(), 2000);
$mismatch = $handovers->initiate($salesperson->fresh(), $supervisor->fresh(), 1500, 'Afternoon handover');
$handovers->receive($mismatch->fresh(), $supervisor->fresh(), 1400, 'a bundle of 100 was missing');
$pending = $handovers->initiate($salesperson->fresh(), $supervisor->fresh(), 500, 'Evening handover');

// Yesterday's closing + today's (a small discrepancy for the queue).
app(CashClosingService::class)->submit($branch, $supervisor->fresh(), now()->subDay()->toDateString(), 2000);
app(CashClosingService::class)->submit($branch, $supervisor->fresh(), now()->toDateString(), 1900, 'Counted at 8 pm');

echo "OK admin=cashadmin sup=cashsup sale=cashsale password=Cash#2026 branch={$branch->id} pending={$pending->id}\n";
