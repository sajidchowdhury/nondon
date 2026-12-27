<?php

/**
 * Session 7.8 — browser-evidence fixtures for the Stock Control UI (the
 * scope-stock1 pattern, the 6.7/6.8 seed-script convention): seeds the app
 * DB and creates known users + a realistic stock-control state through the
 * REAL services. Run via `php scripts/...` with the app env (APP_KEY +
 * DB_* exported) against the sandbox's local `nondon` database.
 *
 * The state it builds (every surface gets rows):
 *  - an IN_PROGRESS count at B1 with two scan findings (the count sheet);
 *  - a COUNTED count at B1 (one garment missing — the review + submit
 *    surface with the missing-count warning);
 *  - a SUBMITTED count at B1 (per-line reasons — the admin's decisions);
 *  - an APPROVED count at B2 (the closed history);
 *  - a MISSING garment at B2 via the real WF-7 shortage (the recovery
 *    report surface) with a PENDING recovery report filed;
 *  - an AVAILABLE B1 garment scanned at B2 (the misplaced report surface);
 *  - an OPEN transfer discrepancy at B2 (the WF-21 queue) — the shortage
 *    below carries it.
 */

use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\StockCount\Services\MisplacedGarmentService;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Services\TransferService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

foreach ([RolePermissionSeeder::class, BranchSeeder::class, FiscalYearSeeder::class, PaymentMethodsSeeder::class] as $seeder) {
    Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
}

$b1 = Branch::where('code', 'B1')->first();
$b2 = Branch::where('code', 'B2')->first();

$make = function (string $username, string $name, string $role, ?Branch $b, bool $online = false) use ($b1) {
    $b ??= $b1;
    $user = User::firstOrCreate(
        ['username' => $username],
        [
            'full_name' => $name,
            'assigned_branch_id' => $b?->id,
            'is_online_channel' => $online,
            'password_hash' => bcrypt('Stock#2026'),
            'force_password_change' => false,
            'is_active' => true,
        ],
    );
    $user->assignRole($role);

    return $user->fresh();
};

$main = Branch::where('type', 'main')->first() ?? Branch::where('code', 'M')->first();
$channel = Branch::where('is_online_channel', true)->first();
$admin = $make('stockadmin', 'Stock Admin', 'main_branch_admin', $main);
$supB1 = $make('stocksup1', 'Rafiq Ahmed (B1 Supervisor)', 'branch_supervisor', $b1);
$supB2 = $make('stocksup2', 'Nusrat Jahan (B2 Supervisor)', 'branch_supervisor', $b2);
$supOn = $make('stocksupon', 'Online Channel Supervisor', 'online_supervisor', $channel, true);
$saleB1 = $make('stocksale1', 'Mita Akter (B1 Salesperson)', 'salesperson', $b1);

$product = Product::factory()->create(['name' => 'Classic Tee (Stock UI)']);
$g = fn (Branch $b) => Garment::factory()
    ->atBranch($b)
    ->forProduct($product)
    ->create(['current_status' => Garment::STATUS_AVAILABLE]);

$counts = app(StockCountService::class);

// ONE OPEN COUNT PER BRANCH — the four open stages live on four branches:
// in_progress@B1 (the scan box), counted@B2 (the review + submit with the
// missing-count warning), submitted@M (the admin's per-line decisions),
// approved@ON (the closed history). The guard is the workflow itself.

// 1. IN_PROGRESS at B1 with two findings scanned (the sheet's scan box).
$g1 = $g($b1);
$g2 = $g($b1);
$inProgress = $counts->initiate($supB1, $b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'Evidence: in-progress count');
$counts->recordFinding($inProgress->fresh(), $g1->barcode, $saleB1);
$counts->recordFinding($inProgress->fresh(), $g2->barcode, $saleB1);

// 2. COUNTED at B2 — one garment missing (the review + submit with the warning).
$g($b2);
$counted = $counts->initiate($supB2, $b2, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'Evidence: counted count');
$counted = $counts->complete($counted->fresh(), $supB2);

// 3. SUBMITTED at M — one garment missing with the supervisor's reason
//    (the admin console's per-line decisions).
$g($main);
$submitted = $counts->initiate($admin, $main, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'Evidence: submitted count');
$submitted = $counts->complete($submitted->fresh(), $admin);
$submittedLine = StockCountLine::where('stock_count_id', $submitted->id)->where('discrepancy_type', 'missing')->firstOrFail();
$submitted = $counts->submit($submitted->fresh(), $admin, [(int) $submittedLine->id => 'Shelf recounted twice — the garment is gone']);

// 4. APPROVED at the channel — the closed history with the release.
$g($channel);
$approved = $counts->initiate($supOn, $channel, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'Evidence: approved count');
$approved = $counts->complete($approved->fresh(), $supOn);
$approvedLine = StockCountLine::where('stock_count_id', $approved->id)->where('discrepancy_type', 'missing')->firstOrFail();
$approved = $counts->submit($approved->fresh(), $supOn, [(int) $approvedLine->id => 'Written off after the stock take']);
$adjustments = app(StockAdjustmentService::class);
$adjustments->decide($approvedLine->fresh(), $admin, 'approve');
$approved = $counts->finalize($approved->fresh(), $admin, 'approve');

// 5. The WF-7 shortage: B1 → B2 dispatched with TWO garments, received with
//    ONE — the other is `missing` at B2 and carries an OPEN discrepancy row
//    (the WF-21 queue); the recovery report is filed and stays PENDING.
$shortageGarment = $g($b1);
$receivedGarment = $g($b1);
$transfers = app(TransferService::class);
$request = $transfers->createRequest($supB1, $b1, $b2, [$shortageGarment->id, $receivedGarment->id]);
$transfers->approve($request->fresh(), $admin);
$transfers->dispatch($request->fresh(), $supB1);
Auth::login($admin);
$transfers->receive($request->fresh(), $admin, [$receivedGarment->id], 'One garment not found at receiving');
Auth::logout();

$missingNow = $shortageGarment->fresh();
app(GarmentRecoveryService::class)->report($missingNow, $supB2, 'Physically verified on our shelf — barcode and condition checked');
$pendingRecovery = StockAdjustment::where('garment_id', $missingNow->id)->where('status', StockAdjustment::STATUS_PENDING)->firstOrFail();

// 6. An AVAILABLE B1 garment scanned at B2 (the misplaced report surface,
//    filed and pending — the decision rides the shared queue).
$misplacedTarget = $g($b1);
$misplaced = app(MisplacedGarmentService::class)->report($misplacedTarget, $supB2, 'Scanned on our receiving bench — the tag reads B1 stock');

echo "OK admin=stockadmin sup1=stocksup1 sup2=stocksup2 sale=stocksale1 password=Stock#2026\n";
echo "counts in_progress={$inProgress->count_number}#{$inProgress->id} counted={$counted->count_number}#{$counted->id} submitted={$submitted->count_number}#{$submitted->id} approved={$approved->count_number}#{$approved->id}\n";
echo "recovery pending={$pendingRecovery->id} garment={$missingNow->id} misplaced target={$misplacedTarget->id} pending={$misplaced->id} shortage discrepancy=".TransferDiscrepancy::where('transfer_request_id', $request->id)->firstOrFail()->id."\n";
