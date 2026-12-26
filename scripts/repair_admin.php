<?php

/**
 * Local repair utility: inspect the connected database and restore the seeded
 * admin account to the intended credentials.
 *
 * Safe to re-run. Never touches schema, never drops data, never creates
 * duplicate accounts: the account is created (only if missing) through the
 * application's own idempotent seeder chain, then its credentials are set.
 *
 * Usage (from the project root, inside the container or with PHP available):
 *   php scripts/repair_admin.php "Nondon@2025"
 *
 * The password is taken from the command line argument on purpose — it must
 * never be hardcoded into source code.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$password = $argv[1] ?? null;

if (! $password || strlen($password) < 8) {
    fwrite(STDERR, "Usage: php scripts/repair_admin.php \"<new-password>\" (min 8 chars)\n");
    exit(1);
}

$default = config('database.default');
$connection = config("database.connections.{$default}");

echo "=== 1. Environment facts (no secrets) ===\n";
echo 'DB engine/connection : '.$connection['driver']."\n";
echo 'DB host:port         : '.$connection['host'].':'.$connection['port']."\n";
echo 'DB database          : '.$connection['database']."\n";
echo 'Session driver       : '.config('session.driver')."\n";
echo 'APP_KEY set          : '.(config('app.key') ? 'yes' : 'NO  <-- run: php artisan key:generate --force')."\n";
echo 'Login max attempts   : '.config('auth.login.max_attempts')."\n";

echo "\n=== 2. Current users table (".User::count()." row(s)) ===\n";
$columns = ['id', 'username', 'email', 'is_active', 'locked_at', 'failed_login_attempts', 'force_password_change', 'created_at'];
foreach (User::query()->orderBy('id')->get($columns) as $row) {
    echo sprintf(
        "  #%d | username=%s | email=%s | active=%s | locked=%s | failed=%d | force_pw_change=%s\n",
        $row->id,
        $row->username,
        $row->email,
        $row->is_active ? 'yes' : 'no',
        $row->locked_at ? $row->locked_at->toDateTimeString() : 'never',
        $row->failed_login_attempts,
        $row->force_password_change ? 'yes' : 'no'
    );
}

$admin = User::where('username', 'admin')->first();

echo "\n=== 3. Admin account ===\n";
if (! $admin) {
    echo "No admin account found — running the application's own seeder chain (idempotent, firstOrCreate only)...\n";
    Artisan::call('db:seed', ['--force' => true]);
    echo Artisan::output();

    $admin = User::where('username', 'admin')->first();

    if (! $admin) {
        fwrite(STDERR, " Seeder chain did not produce an admin account. No changes made beyond the seeder run itself.\n");
        exit(1);
    }
    echo "Admin account CREATED via AdminUserSeeder (id={$admin->id}).\n";
} else {
    echo "Admin account already exists (id={$admin->id}) — data preserved, credentials being reset below.\n";
}

// Reset credentials with the application's actual hashing mechanism.
$admin->password_hash = Hash::make($password);
$admin->save();

// Inspected implementations before use:
// - unlock(): clears locked_at + locked_by, resets failed_login_attempts to 0.
// - force_password_change=true is the intended first-login workflow (the
//   AdminUserSeeder sets it and ForcePasswordChangeMiddleware enforces it).
$admin->unlock();
$admin->force_password_change = true;

if (! $admin->is_active) {
    $admin->is_active = true;
    echo "Note: account was inactive — set is_active=true to match the seeded convention.\n";
}
$admin->save();

echo "\n=== 4. Verification (fresh read from the database) ===\n";
$check = User::where('username', 'admin')->first();

echo 'User found           : '.($check ? 'yes (id='.$check->id.')' : "NO\n");
echo 'Hash::check(password): '.(Hash::check($password, $check->getAuthPassword()) ? 'TRUE' : 'FALSE')."\n";
echo 'isActive()           : '.($check->isActive() ? 'true' : 'false')."\n";
echo 'isLocked()           : '.($check->isLocked() ? 'true' : 'false')."\n";
echo 'force_password_change: '.($check->force_password_change ? 'true (first login will require a password change)' : 'false')."\n";
echo 'Roles                : '.$check->getRoleNames()->implode(', ')."\n";
echo 'assigned_branch_id   : '.$check->assigned_branch_id."\n";

if (! Hash::check($password, $check->getAuthPassword())) {
    fwrite(STDERR, "\nVERIFICATION FAILED — the stored hash does not match the given password.\n");
    exit(1);
}

echo "\nRepair complete. Log in at the application URL with:\n";
echo "  Username: admin\n";
echo "  Password: (the password you passed to this script)\n";
echo "The first login will redirect to the mandatory password-change page (by design).\n";
