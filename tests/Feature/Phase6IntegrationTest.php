<?php

/*

|--------------------------------------------------------------------------
| Session 6.9 — Phase 6 Integration & Hardening (docs/23 §Session 6.9)
|--------------------------------------------------------------------------
|
| End-to-end proof of the whole Phase 6 vertical through the REAL services
| (the Phase5IntegrationTest pattern — describe blocks, the p6 helpers,
| beforeEach seeders):
|
|  1. THE CASH LIFECYCLE E2E across TWO REAL DAYS (Carbon::setTestNow —
|     every performed_at is stamped by the services at the travelled time,
|     so the day windows are genuine): POS cash sale → salesperson credited
|     → handover initiated + received matched → branch credited → closing
|     (expected exact) → day 2: sale → mismatched handover → expense
|     approved → closing with a discrepancy → the admin resolves BOTH the
|     closing and the mismatch with explicit adjustments → every ledger row
|     exact; mirror = Σ ledger at EVERY step (the three-way agreement).
|  2. EXPENSE COMPOSITION — submit → approve (branch debit) → the next
|     closing's expected reflects it; rejection leaves zero cash trail.
|  3. SUPPLIER MONEY E2E — receive (accrual) → partial payment (outstanding
|     decrement + main-branch debit) → duplicate flagged → credit note on a
|     supplier-returned report (direction exact, no cash) → reversal
|     (counter-row + restore) → the deactivation guard on the live balance.
|  4. PAYMENT-METHOD MATRIX — split sales (exact legs), the forward-only
|     flag semantics, the last-cash-method guard.
|  5. 5-ROLE ROUTE MATRIX + scoping — every Phase 6 route, 200 vs 403, the
|     branch/channel walls.
|  6. AUDIT COMPLETENESS — every Phase 6 action inside its transaction; a
|     rolled-back write leaves ZERO audit rows.
|  7. SENSITIVE DATA — supplier/cost fields never on a non-admin Phase 6
|     screen; the private evidence path never leaks; cross-branch balances
|     never leak.
|  8. ADR-018 — list pinning + the app-TZ day window (the UTC-evening
|     money case through the REAL services).
|  9. FISCAL-YEAR GATES — closed-FY EXP/SPAY refusals; ZERO garment
|     movement rows across the whole vertical (the money-only rule).
| 10. PERFORMANCE (docs/06) — lookups < 200ms, closing < 500ms on a
|     1,000-row day, bounded list queries, the index backstops.
| 11. CONTENTION CONSOLIDATION — the Phase 6 race suites registered.
| 12. DOCUMENTATION CLOSURE — ADR 027-030 cited from their code.
|
| Helpers are p6-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingList;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverList;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashAccountService;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashDiscrepancyService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Catalog\Models\Product;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Exceptions\SupplierPaymentException;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Purchasing\Services\ReceivingService;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use App\Modules\Purchasing\Services\SupplierService;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\PaymentMethodService;
use App\Modules\Sales\Services\SaleService;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

const P6_DAY_1 = '2026-12-20 09:00:00';
const P6_DAY_2 = '2026-12-21 09:00:00';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    Storage::fake('local');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->main = Branch::where('type', 'main')->first();
    $this->online = Branch::where('is_online_channel', true)->first();

    $this->ledger = app(CashLedgerService::class);
    $this->handovers = app(CashHandoverService::class);
    $this->closings = app(CashClosingService::class);
    $this->discrepancies = app(CashDiscrepancyService::class);
    $this->expenses = app(ExpenseService::class);
    $this->payments = app(SupplierPaymentService::class);
    $this->queries = app(CashQueryService::class);
    $this->sales = app(SaleService::class);

    $this->admin = adminUser();
    $this->supervisor = supervisor($this->b1);
    $this->salesperson = salesperson($this->b1);
});

afterEach(function () {
    Carbon::setTestNow();
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this; the `p6` prefix)
|--------------------------------------------------------------------------
*/

function p6At(string $time): void
{
    Carbon::setTestNow(Carbon::parse($time, config('app.timezone')));
}

function p6BranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)->where('branch_id', $branch->id)->firstOrFail();
}

/**
 * A PRE-DECISION pending expense — the shape approve()/reject() still serve
 * (since the owner's decision of 2026-12-29 the real submit records AND
 * pays; nothing creates a pending row any more).
 */
function p6LegacyPendingExpense(User $submitter, Branch $branch, string $category, float $amount, ?string $note = null): Expense
{
    return Expense::create([
        'expense_number' => 'EXP-LEGACY-'.uniqid(),
        'branch_id' => $branch->id,
        'category' => $category,
        'amount' => $amount,
        'expense_date' => now()->toDateString(),
        'description' => $note,
        'submitted_by' => $submitter->id,
        'submitted_at' => now(),
        'created_at' => now(),
        'status' => Expense::STATUS_PENDING,
    ]);
}

function p6SalespersonAccount(User $user): ?CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_SALESPERSON)->where('user_id', $user->id)->first();
}

/** The ledger's truth: Σ signed amounts on the account. */
function p6LedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/** The three-way agreement: the mirror == Σ ledger rows. */
function p6MirrorIsLedger(CashAccount $account, string $step): void
{
    test()->assertEquals(
        round(p6LedgerSum((int) $account->id), 2),
        round((float) $account->fresh()->current_balance, 2),
        "{$step}: mirror ({$account->fresh()->current_balance}) != Σ ledger on account #{$account->id}"
    );
}

/** The account's rows as a compact, ordered fact list. */
function p6Rows(int $accountId): array
{
    return CashTransaction::where('cash_account_id', $accountId)->orderBy('id')->get()
        ->map(fn (CashTransaction $r) => [$r->transaction_type, (float) $r->amount, $r->reference_type, $r->reference_id ? (int) $r->reference_id : null, (float) $r->balance_after])
        ->all();
}

/** A REAL POS sale (through SaleService + the registered collection listener). */
function p6Sale(User $seller, Branch $branch, float $amount, string $method = 'cash', ?string $reference = null): SaleInvoice
{
    [$product] = productWithPrice($amount, $amount / 2);
    $garment = availableGarmentAtBranch($branch, $product);

    $payment = ['method' => $method, 'amount' => $amount];
    if ($reference !== null) {
        $payment['reference'] = $reference;
    }

    auth()->login($seller);
    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'items' => [['garment_id' => $garment->id, 'discount' => 0]],
        'payments' => [$payment],
    ]);
    auth()->logout();

    return $invoice;
}

/** A REAL confirmed + received purchase (the accrual books the owed money). */
function p6ReceivedPurchase(Supplier $supplier, float $unitCost, int $qty, User $admin): Purchase
{
    auth()->login($admin);
    $product = Product::factory()->create();
    $purchasing = app(PurchasingService::class);
    $purchase = $purchasing->createPurchase([
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => FiscalYear::active()->first()->id,
        'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $product->id, 'ordered_quantity' => $qty, 'unit_cost' => $unitCost]],
    ]);
    $purchasing->confirmPurchase($purchase);
    $purchase = $purchase->fresh('items');
    app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => $qty], $admin);
    auth()->logout();

    return $purchase->fresh('items');
}

/** A supplier-return damage report (the credit-note linkage). */
function p6ReturnReport(User $admin): DamageReport
{
    $branch = Branch::where('code', 'B1')->first();
    $garment = Garment::factory()->available()->atBranch($branch)->forProduct(Product::factory()->create())->create();

    return DamageReport::create([
        'report_number' => 'DMG-P6-'.uniqid(),
        'garment_id' => $garment->id,
        'branch_id' => $branch->id,
        'reported_by' => $admin->id,
        'reported_at' => now(),
        'damage_description' => 'Torn seam — supplier return fixture',
        'disposition' => DamageReport::DISPOSITION_RETURN_TO_SUPPLIER,
        'status' => 'pending',
    ]);
}

/*
|--------------------------------------------------------------------------
| 1. The cash lifecycle E2E — two real days
|--------------------------------------------------------------------------
*/

describe('the cash lifecycle E2E — sale → collection → handover → closing → discrepancy → resolution, across two real days', function () {
    it('drives the whole vertical through the real services with every ledger row exact and mirror = Σ ledger at every step', function () {
        $s = $this->salesperson;
        $v = $this->supervisor;
        $admin = $this->admin;
        $drawer = p6BranchAccount($this->b1);

        // ── DAY 1 ─────────────────────────────────────────────────────────
        p6At(P6_DAY_1);

        $movementsBefore = InventoryMovement::count();

        // 09:10 — a cash sale: the listener credits the SALESPERSON (decision 1).
        p6At('2026-12-20 09:10:00');
        $sale1 = p6Sale($s, $this->b1, 5000);
        $sAccount = p6SalespersonAccount($s);

        $this->assertNotNull($sAccount, 'the first cash touch provisioned the salesperson account');

        expect(p6Rows($sAccount->id))->toBe([['sale_collection', 5000.0, 'sale_invoice', $sale1->id, 5000.0]])
            ->and(p6Rows($drawer->id))->toBe([], 'the branch drawer is funded BY handovers — never by sales');
        p6MirrorIsLedger($sAccount, 'day 1 — sale 1');

        // 09:20 — a split cash + bKash sale: exactly the cash leg.
        p6At('2026-12-20 09:20:00');
        [$product] = productWithPrice(5000, 2500);
        $garment = availableGarmentAtBranch($this->b1, $product);
        auth()->login($s);
        $sale2 = $this->sales->complete($s, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id, 'discount' => 0]],
            'payments' => [['method' => 'cash', 'amount' => 2000], ['method' => 'bkash', 'amount' => 3000, 'reference' => 'TRX-P6-1']],
        ]);
        auth()->logout();

        expect(p6Rows($sAccount->id))->toHaveCount(2)
            ->and(p6Rows($sAccount->id)[1])->toBe(['sale_collection', 2000.0, 'sale_invoice', $sale2->id, 7000.0])
            ->and(p6Rows($drawer->id))->toBe([]);
        p6MirrorIsLedger($sAccount, 'day 1 — split sale');

        // 10:00 — the handover: initiate → receive matched → the two legs.
        p6At('2026-12-20 10:00:00');
        $handover1 = $this->handovers->initiate($s, $v, 7000, 'day 1 takings');
        [$received1, $out1, $in1] = $this->handovers->receive($handover1->fresh(), $v, 7000);

        expect($received1->status)->toBe(CashHandover::STATUS_MATCHED)
            ->and(p6Rows($drawer->id))->toBe([['handover_in', 7000.0, 'cash_handover', $handover1->id, 7000.0]])
            ->and(p6Rows($sAccount->id)[2])->toBe(['handover_out', -7000.0, 'cash_handover', $handover1->id, 0.0])
            ->and((float) $out1->balance_after)->toBe(0.0)
            ->and((float) $in1->balance_after)->toBe(7000.0);
        p6MirrorIsLedger($sAccount, 'day 1 — handover (salesperson)');
        p6MirrorIsLedger($drawer, 'day 1 — handover (branch)');

        // 17:00 — the closing: expected = opening 0 + handover_in 7,000.
        p6At('2026-12-20 17:00:00');
        $closing1 = $this->closings->submit($this->b1, $v, '2026-12-20', 7000, 'day 1 close');

        expect((float) $closing1->opening_cash)->toBe(0.0)
            ->and((float) $closing1->expected_closing_cash)->toBe(7000.0)
            ->and((float) $closing1->counted_cash)->toBe(7000.0)
            ->and((float) $closing1->discrepancy)->toBe(0.0)
            ->and($closing1->status)->toBe(CashClosing::STATUS_SUBMITTED)
            ->and(CashTransaction::where('reference_type', 'cash_closing')->count())->toBe(0, 'closings observe — never move money');

        // ── DAY 2 ─────────────────────────────────────────────────────────
        p6At(P6_DAY_2);

        // 09:10 — a cash sale.
        p6At('2026-12-21 09:10:00');
        $sale3 = p6Sale($s, $this->b1, 3000);

        expect((float) $sAccount->fresh()->current_balance)->toBe(3000.0);

        // 10:00 — a MISMATCHED handover: 3,000 claimed, 2,850 counted.
        p6At('2026-12-21 10:00:00');
        $handover2 = $this->handovers->initiate($s, $v, 3000, 'day 2 takings');
        [$received2] = $this->handovers->receive($handover2->fresh(), $v, 2850, 'a bundle of 150 missing');

        expect($received2->status)->toBe(CashHandover::STATUS_MISMATCHED)
            ->and((float) $received2->discrepancy_amount)->toBe(150.0)
            ->and((float) $sAccount->fresh()->current_balance)->toBe(150.0, 'the residue stays on the salesperson account (decision 6)')
            ->and((float) $drawer->fresh()->current_balance)->toBe(9850.0);
        p6MirrorIsLedger($sAccount, 'day 2 — mismatched handover (salesperson)');
        p6MirrorIsLedger($drawer, 'day 2 — mismatched handover (branch)');

        // 11:00 — an expense recorded AND paid in one step (the owner's
        // decision of 2026-12-29): the branch debit — the supervisor holds
        // no cash box, so the drawer pays.
        p6At('2026-12-21 11:00:00');
        $expense = $this->expenses->submit($v, $this->b1, expenseHead('Electricity'), 400, '2026-12-21', 'June bill');
        $expenseDebit = CashTransaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->firstOrFail();

        expect((float) $expenseDebit->amount)->toBe(-400.0)
            ->and((float) $expenseDebit->balance_after)->toBe(9450.0)
            ->and((float) $drawer->fresh()->current_balance)->toBe(9450.0);
        p6MirrorIsLedger($drawer, 'day 2 — expense approved');

        // 17:00 — the closing with a discrepancy: opening 7,000 (day 1's
        // counted) + 2,850 − 400 = 9,450 expected; 9,300 counted → −150.
        p6At('2026-12-21 17:00:00');
        $closing2 = $this->closings->submit($this->b1, $v, '2026-12-21', 9300, 'day 2 close');

        expect((float) $closing2->opening_cash)->toBe(7000.0, "the previous closing's COUNTED truth carries forward")
            ->and((float) $closing2->expected_closing_cash)->toBe(9450.0)
            ->and((float) $closing2->counted_cash)->toBe(9300.0)
            ->and((float) $closing2->discrepancy)->toBe(-150.0);

        // The queue holds both the closing and the mismatch.
        $queue = $this->queries->pendingResolutions();
        expect($queue['closings']->pluck('id')->all())->toBe([$closing2->id])
            ->and($queue['handovers']->pluck('id')->all())->toBe([$handover2->id]);

        // 18:00 — the admin resolves the closing with an EXPLICIT adjustment
        // (the drawer really held 9,300 — the ledger is aligned to it) and
        // the mismatch as a shortage accepted on the salesperson's residue.
        p6At('2026-12-21 18:00:00');
        [$resolvedClosing, $closingAdjustments] = $this->discrepancies->resolveClosing($closing2->fresh(), $admin, 'counting_error', 'Recounted: 9,300 was in the drawer.', [
            ['account' => $drawer->id, 'amount' => -150, 'reason' => 'Align the ledger to the counted drawer'],
        ]);
        [$resolvedMismatch, $mismatchAdjustments] = $this->discrepancies->resolveMismatch($handover2->fresh(), $admin, 'shortage_accepted', 'The 150 was lost from the till.', [
            ['account' => $sAccount->id, 'amount' => -150, 'reason' => 'Shortage accepted'],
        ]);

        expect($resolvedClosing->status)->toBe(CashClosing::STATUS_RESOLVED)
            ->and($resolvedMismatch->status)->toBe(CashHandover::STATUS_RESOLVED)
            ->and((float) $drawer->fresh()->current_balance)->toBe(9300.0)
            ->and((float) $sAccount->fresh()->current_balance)->toBe(0.0);
        p6MirrorIsLedger($drawer, 'day 2 — resolutions');
        p6MirrorIsLedger($sAccount, 'day 2 — resolutions');

        // ── THE COMPLETE LEDGER, ROW BY ROW ───────────────────────────────
        expect(p6Rows($sAccount->id))->toBe([
            ['sale_collection', 5000.0, 'sale_invoice', $sale1->id, 5000.0],
            ['sale_collection', 2000.0, 'sale_invoice', $sale2->id, 7000.0],
            ['handover_out', -7000.0, 'cash_handover', $handover1->id, 0.0],
            ['sale_collection', 3000.0, 'sale_invoice', $sale3->id, 3000.0],
            ['handover_out', -2850.0, 'cash_handover', $handover2->id, 150.0],
            ['adjustment', -150.0, 'cash_handover', $handover2->id, 0.0],
        ]);

        expect(p6Rows($drawer->id))->toBe([
            ['handover_in', 7000.0, 'cash_handover', $handover1->id, 7000.0],
            ['handover_in', 2850.0, 'cash_handover', $handover2->id, 9850.0],
            ['expense', -400.0, 'expense', $expense->id, 9450.0],
            ['adjustment', -150.0, 'cash_closing', $closing2->id, 9300.0],
        ]);

        // The money-only rule: ZERO garment movements from the whole vertical
        // beyond the sales' own goods (the sale movements are the sales').
        $saleMovementCount = InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count();

        expect(InventoryMovement::count())->toBe($movementsBefore + $saleMovementCount, 'no handover / closing / expense / resolution wrote a garment movement')
            ->and($saleMovementCount)->toBe(3, 'exactly the three sales\' own goods movements — the money flows added none');

        // The audit chain of the whole vertical — every action present with
        // the right category.
        foreach ([
            'sale.complete' => 'sales', 'handover.initiate' => 'cash', 'handover.complete' => 'cash', 'handover.mismatch' => 'cash',
            'cash.closing.submit' => 'cash', 'expense.submit' => 'expenses', 'cash.discrepancy.resolve' => 'cash',
        ] as $action => $category) {
            expect(AuditLog::where('action', $action)->count())->toBeGreaterThan(0, "{$action} audited");

            expect(AuditLog::where('action', $action)->where('category', '!=', $category)->count())->toBe(0, "{$action} category");
        }

        // The booked expense's ONE audit entry carries its money facts (paid
        // at once — the owner's decision of 2026-12-29: there is no separate
        // approve entry any more). The `expense.approve` assertion the chain
        // used to carry is replaced by these three on the money entry itself.
        $expenseAudit = AuditLog::where('action', 'expense.submit')->firstOrFail();

        expect((int) $expenseAudit->new_values['cash_transaction_id'])->toBe((int) $expenseDebit->id, 'the audit entry names the debit it wrote')
            ->and($expenseAudit->new_values['status'])->toBe(Expense::STATUS_APPROVED)
            ->and(AuditLog::where('action', 'expense.approve')->count())->toBe(0, 'no separate approval entry — the booking paid');

        expect(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(2, 'closing + mismatch resolutions')
            ->and(AuditLog::where('action', 'cash.closing.submit')->count())->toBe(2);
    });
});

/*
|--------------------------------------------------------------------------
| 2. Expense composition
|--------------------------------------------------------------------------
*/

describe('expense composition — approval is the money event, the next closing sees it', function () {
    it('submit → approve debits the drawer and the next closing\'s expected reflects it; a rejection leaves zero cash trail', function () {
        p6At(P6_DAY_1);
        $v = $this->supervisor;
        $drawer = p6BranchAccount($this->b1);

        // Fund the drawer through a real handover so the closing has an opening.
        $s = $this->salesperson;
        p6Sale($s, $this->b1, 2000);
        $handover = $this->handovers->initiate($s, $v, 2000);
        $this->handovers->receive($handover->fresh(), $v, 2000);
        $this->closings->submit($this->b1, $v, '2026-12-20', 2000);

        p6At(P6_DAY_2);
        $approved = $this->expenses->submit($v, $this->b1, expenseHead('Repairs'), 600, '2026-12-21', 'fan', null, Expense::PAID_FROM_DRAWER);

        // Refusal is the fate of a PRE-DECISION pending row only (nothing
        // creates one any more).
        $rejected = p6LegacyPendingExpense($v, $this->b1, expenseHead('Misc'), 250, 'tea');
        $this->expenses->reject($rejected->fresh(), $this->admin, 'Not a branch expense');

        $rowsBefore = CashTransaction::count();

        $expected = $this->closings->computeExpected($this->b1, '2026-12-21');

        expect((float) $expected['opening_cash'])->toBe(2000.0)
            ->and((float) $expected['expenses'])->toBe(600.0, 'the approved expense is the day\'s expense term')
            ->and((float) $expected['expected_closing_cash'])->toBe(1400.0)
            ->and((float) $expected['salesperson_residue'])->toBe(0.0);

        // The rejection left no cash row — the ledger count is unchanged by it.
        expect(CashTransaction::where('reference_type', 'expense')->where('reference_id', $rejected->id)->count())->toBe(0);

        $closing = $this->closings->submit($this->b1, $v, '2026-12-21', 1400);

        expect((float) $closing->discrepancy)->toBe(0.0)
            ->and(CashTransaction::count())->toBe($rowsBefore, 'the closing itself wrote nothing')
            ->and((float) $drawer->fresh()->current_balance)->toBe(1400.0);
        p6MirrorIsLedger($drawer, 'expense composition');
    });
});

/*
|--------------------------------------------------------------------------
| 3. Supplier money E2E
|--------------------------------------------------------------------------
*/

describe('supplier money E2E — receive → pay → flag → credit note → reverse → the deactivation guard', function () {
    it('the outstanding tracks every step with the main-branch cash rows exact', function () {
        $admin = $this->admin;
        $supplier = Supplier::factory()->create(['name' => 'P6 Textiles']);
        $mainDrawer = p6BranchAccount($this->main);

        // Receive: the accrual.
        $purchase = p6ReceivedPurchase($supplier, 250, 40, $admin); // 10,000 owed

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(10000.0)
            ->and($purchase->accruedCost())->toBe(10000.0)
            ->and(CashTransaction::where('transaction_type', 'supplier_payment')->count())->toBe(0, 'goods in ≠ cash out');

        // Partial payment: outstanding −6,000, ONE main-branch debit.
        $draft = $this->payments->record($admin, $supplier->fresh(), $purchase, 6000, 'bank_transfer', now()->toDateString(), 'BANK-P6-1')['payment'];
        expect($draft->needs_review)->toBeFalse();

        $confirmed = $this->payments->confirm($draft->fresh(), $admin);

        expect($confirmed['outstanding_after'])->toBe(4000.0)
            ->and((float) $mainDrawer->fresh()->current_balance)->toBe(-6000.0, 'not balance-gated — the drawer may go below zero')
            ->and((int) $confirmed['cash_row']->cash_account_id)->toBe((int) $mainDrawer->id);
        p6MirrorIsLedger($mainDrawer, 'supplier payment confirmed');

        // Duplicate attempt: flagged, never blocked.
        $second = $this->payments->record($admin, $supplier->fresh(), $purchase, 6000, 'cash', now()->toDateString(), null, 'second installment');

        expect($second['payment']->needs_review)->toBeTrue()
            ->and($second['possible_duplicate']->id)->toBe($draft->id)
            ->and($second['payment']->status)->toBe(SupplierPayment::STATUS_DRAFT);

        // Credit note on a supplier-returned report: no cash, direction exact.
        $report = p6ReturnReport($admin);
        $credit = $this->payments->record($admin, $supplier->fresh(), null, -1500, 'cash', now()->toDateString(), null, 'defective stock returned', $report->id)['payment'];
        $cashBefore = CashTransaction::count();
        $creditResult = $this->payments->confirm($credit->fresh(), $admin);

        expect($creditResult['cash_row'])->toBeNull()
            ->and(CashTransaction::count())->toBe($cashBefore)
            ->and($creditResult['outstanding_after'])->toBe(2500.0, '4,000 − |−1,500|: what we owe DROPS')
            ->and((int) $credit->fresh()->damage_report_id)->toBe($report->id);

        // Reversal of the payment: the counter-row + the outstanding restored.
        $reversed = $this->payments->reverse($draft->fresh(), $admin, 'Paid against the wrong purchase');

        expect($reversed['outstanding_after'])->toBe(8500.0, '2,500 + 6,000: the settlement came back')
            ->and((float) $mainDrawer->fresh()->current_balance)->toBe(0.0, 'the debit + its credit counter-row cancel on the drawer')
            ->and(CashTransaction::where('transaction_type', 'supplier_payment')->where('reference_id', $draft->id)->count())->toBe(2);
        p6MirrorIsLedger($mainDrawer, 'supplier payment reversed');

        // The deactivation guard fires on the live balance (the Phase 2 guard, finally meaningful).
        try {
            app(SupplierService::class)->deactivate($supplier->fresh());
            $this->fail('a supplier we owe must not be deactivatable');
        } catch (ValidationException $e) {
            expect($e->errors()['is_active'][0])->toContain('outstanding balance');
        }

        // Settle in full → deactivatable.
        $final = $this->payments->record($admin, $supplier->fresh(), null, 8500, 'cash', now()->toDateString())['payment'];
        $this->payments->confirm($final->fresh(), $admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0);

        app(SupplierService::class)->deactivate($supplier->fresh());

        expect($supplier->fresh()->is_active)->toBeFalse();

        // The audit chain.
        foreach (['supplier.payment.record', 'supplier.payment.confirm', 'supplier.payment.reverse'] as $action) {
            expect(AuditLog::where('action', $action)->count())->toBeGreaterThan(0);
            expect(AuditLog::where('action', $action)->where('category', '!=', 'purchasing')->count())->toBe(0);
        }
    });
});

/*
|--------------------------------------------------------------------------
| 4. Payment-method matrix
|--------------------------------------------------------------------------
*/

describe('payment-method matrix — split sales, forward-only flags, the last-cash-method guard', function () {
    it('a cash + bKash sale posts exactly its cash leg; a flag flipped AFTER a sale never re-derives it; the last cash method cannot go', function () {
        $s = $this->salesperson;

        [$product] = productWithPrice(4000, 2000);
        $garment = availableGarmentAtBranch($this->b1, $product);
        auth()->login($s);
        $invoice = $this->sales->complete($s, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000], ['method' => 'bkash', 'amount' => 3000, 'reference' => 'TRX-P6-M']],
        ]);
        auth()->logout();

        $account = p6SalespersonAccount($s);

        expect(p6Rows($account->id))->toBe([['sale_collection', 1000.0, 'sale_invoice', $invoice->id, 1000.0]]);

        // Flip the cash flag OFF after the sale — forward-only: the row stays.
        $cash = PaymentMethod::findByName('cash');
        $otherCash = PaymentMethod::factory()->create(['name' => 'cash_2', 'display_name' => 'Second Cash', 'is_cash_method' => true]);
        app(PaymentMethodService::class)->update($cash, $this->admin, ['is_cash_method' => false]);

        expect(p6Rows($account->id))->toHaveCount(1, 'history is never re-derived');

        // A NEW sale with the now-non-cash 'cash' method posts nothing.
        p6Sale($s, $this->b1, 500);
        expect(p6Rows($account->id))->toHaveCount(1);

        // The last-cash-method guard: with cash_2 the only cash method left,
        // it cannot be deactivated.
        try {
            app(PaymentMethodService::class)->update($otherCash, $this->admin, ['is_active' => false]);
            $this->fail('the last active cash method must be guarded');
        } catch (ValidationException $e) {
            expect($e->errors()['is_active'][0])->toContain('last active cash method');
        }
    });
});

/*
|--------------------------------------------------------------------------
| 5. The 5-role route matrix
|--------------------------------------------------------------------------
*/

describe('permission matrix — all 5 roles × every Phase 6 route', function () {
    it('the admin renders EVERY Phase 6 screen', function () {
        p6At(P6_DAY_1);
        $s = $this->salesperson;
        $v = $this->supervisor;
        p6Sale($s, $this->b1, 1000);
        $handover = $this->handovers->initiate($s, $v, 1000);
        $this->handovers->receive($handover->fresh(), $v, 950);
        $closing = $this->closings->submit($this->b1, $v, '2026-12-20', 900);
        $expense = $this->expenses->submit($v, $this->b1, expenseHead('Rent'), 100, '2026-12-20', 'x', UploadedFile::fake()->image('r.jpg'));
        $supplier = Supplier::factory()->create();
        $payment = $this->payments->record($this->admin, $supplier, null, 100, 'cash', now()->toDateString())['payment'];
        $account = p6SalespersonAccount($s);

        $urls = [
            route('cash.handovers.index'), route('cash.handovers.create'), route('cash.handovers.show', $handover),
            route('cash.closings.index'), route('cash.closings.create'), route('cash.closings.show', $closing),
            route('cash.discrepancies.index'), route('cash.discrepancies.closings.show', $closing), route('cash.discrepancies.handovers.show', $handover),
            route('cash.accounts.index'), route('cash.accounts.ledger', $account),
            route('expenses.index'), route('expenses.create'), route('expenses.show', $expense), route('expenses.evidence', $expense),
            route('supplier-payments.create', $supplier), route('supplier-payments.show', $payment), route('suppliers.show', $supplier),
            route('settings.payment-methods'),
        ];

        foreach ($urls as $url) {
            // The evidence download streams a file (StreamedResponse) — the
            // others are documents; both expose getStatusCode().
            expect($this->actingAs($this->admin)->get($url)->getStatusCode())->toBe(200, "admin must render {$url}");
        }
    });

    it('branch_supervisor: the branch\'s handovers/closings/accounts/expenses + the supplier surfaces and the discrepancy queue 403', function () {
        $v = $this->supervisor;
        $supplier = Supplier::factory()->create();

        foreach (['cash.handovers.index', 'cash.handovers.create', 'cash.closings.index', 'cash.closings.create', 'cash.accounts.index', 'expenses.index', 'expenses.create'] as $route) {
            expect($this->actingAs($v)->get(route($route))->status())->toBe(200, "{$route} as branch supervisor");
        }

        expect($this->actingAs($v)->get(route('cash.discrepancies.index'))->status())->toBe(403)
            ->and($this->actingAs($v)->get(route('suppliers.show', $supplier))->status())->toBe(403, 'the docs/05 §4.1 supplier wall')
            ->and($this->actingAs($v)->get(route('supplier-payments.create', $supplier))->status())->toBe(403);
    });

    it('salesperson: handovers (own) + their own ledger; NOT closings, accounts, expenses, discrepancies, supplier surfaces', function () {
        $s = $this->salesperson;
        $supplier = Supplier::factory()->create();

        expect($this->actingAs($s)->get(route('cash.handovers.index'))->status())->toBe(200)
            ->and($this->actingAs($s)->get(route('cash.handovers.create'))->status())->toBe(200)
            ->and($this->actingAs($s)->get(route('cash.closings.index'))->status())->toBe(403)
            ->and($this->actingAs($s)->get(route('cash.accounts.index'))->status())->toBe(403, 'the salesperson\'s balance lives on the handover surface')
            ->and($this->actingAs($s)->get(route('expenses.index'))->status())->toBe(403)
            ->and($this->actingAs($s)->get(route('cash.discrepancies.index'))->status())->toBe(403)
            ->and($this->actingAs($s)->get(route('suppliers.show', $supplier))->status())->toBe(403)
            ->and($this->actingAs($s)->get(route('settings.payment-methods'))->status())->toBe(403);
    });

    it('online_supervisor: the online channel\'s closings/accounts/expenses; NOT physical handover initiation, the queue, or supplier surfaces', function () {
        $os = onlineSupervisor();
        $supplier = Supplier::factory()->create();

        expect($this->actingAs($os)->get(route('cash.closings.index'))->status())->toBe(200)
            ->and($this->actingAs($os)->get(route('cash.accounts.index'))->status())->toBe(200)
            ->and($this->actingAs($os)->get(route('expenses.index'))->status())->toBe(200)
            ->and($this->actingAs($os)->get(route('cash.handovers.create'))->status())->toBe(403)
            ->and($this->actingAs($os)->get(route('cash.discrepancies.index'))->status())->toBe(403)
            ->and($this->actingAs($os)->get(route('suppliers.show', $supplier))->status())->toBe(403)
            ->and($this->actingAs($os)->get(route('settings.payment-methods'))->status())->toBe(403);
    });

    it('online_team: nothing in Phase 6 (403 everywhere) — the channel\'s cash is the online supervisor\'s', function () {
        $ot = onlineTeamMember();
        $supplier = Supplier::factory()->create();

        foreach (['cash.handovers.index', 'cash.handovers.create', 'cash.closings.index', 'cash.closings.create', 'cash.accounts.index', 'expenses.index', 'expenses.create', 'cash.discrepancies.index', 'settings.payment-methods'] as $route) {
            expect($this->actingAs($ot)->get(route($route))->status())->toBe(403, "{$route} as online team");
        }

        expect($this->actingAs($ot)->get(route('suppliers.show', $supplier))->status())->toBe(403);
    });

    it('branch scoping — a B2 supervisor never SEES B1\'s documents (403, no-existence-leak) and the ledger view walls between branches', function () {
        $s = $this->salesperson;
        $v = $this->supervisor;
        p6Sale($s, $this->b1, 1000);
        $handover = $this->handovers->initiate($s, $v, 1000);
        $closing = $this->closings->submit($this->b1, $v, '2026-12-20', 0);
        $otherSupervisor = supervisor($this->b2);

        expect($this->actingAs($otherSupervisor)->get(route('cash.handovers.show', $handover))->status())->toBe(403)
            ->and($this->actingAs($otherSupervisor)->get(route('cash.closings.show', $closing))->status())->toBe(403)
            ->and($this->actingAs($otherSupervisor)->get(route('cash.accounts.ledger', p6BranchAccount($this->b1)))->status())->toBe(403)
            ->and($this->actingAs($otherSupervisor)->get(route('cash.accounts.ledger', p6SalespersonAccount($s)))->status())->toBe(403, 'the B1 salesperson account is outside B2');
    });
});

/*
|--------------------------------------------------------------------------
| 6. Audit completeness
|--------------------------------------------------------------------------
*/

describe('audit completeness — every Phase 6 action inside its transaction', function () {
    it('every action writes its audit row with the right category and actor; a ROLLED-BACK write leaves ZERO audit rows', function () {
        p6At(P6_DAY_1);
        $s = $this->salesperson;
        $v = $this->supervisor;
        $admin = $this->admin;

        p6Sale($s, $this->b1, 2000);
        $matched = $this->handovers->initiate($s, $v, 1000, 'audit fixture — matched');
        $this->handovers->receive($matched->fresh(), $v, 1000);
        $handover = $this->handovers->initiate($s, $v, 1000, 'audit fixture');
        $this->handovers->receive($handover->fresh(), $v, 950);
        $closing = $this->closings->submit($this->b1, $v, '2026-12-20', 900);
        $this->discrepancies->resolveClosing($closing->fresh(), $admin, 'shortage_accepted', 'audit');
        $this->discrepancies->resolveMismatch($handover->fresh(), $admin, 'shortage_accepted', 'audit');

        // A booked expense is paid at once (the owner's decision of
        // 2026-12-29) — its ONE audit entry is `expense.submit`. The settle
        // actions below run on PRE-DECISION pending rows, the only rows they
        // still serve.
        $paid = $this->expenses->submit($v, $this->b1, expenseHead('Courier'), 20, '2026-12-20', 'audit');
        $expense = p6LegacyPendingExpense($v, $this->b1, expenseHead('Rent'), 100, 'audit');
        $this->expenses->approve($expense->fresh(), $admin);
        $rejected = p6LegacyPendingExpense($v, $this->b1, expenseHead('Misc'), 50, 'audit');
        $this->expenses->reject($rejected->fresh(), $admin, 'audit');

        $supplier = Supplier::factory()->create();
        $payment = $this->payments->record($admin, $supplier, null, 100, 'cash', now()->toDateString())['payment'];
        $this->payments->confirm($payment->fresh(), $admin);
        $this->payments->reverse($payment->fresh(), $admin, 'audit');

        $drawer = p6BranchAccount($this->b1);
        app(CashAccountService::class)->postOpeningBalance($admin, $drawer, 250, 'audit fixture');

        app(PaymentMethodService::class)->update(PaymentMethod::findByName('card'), $admin, ['display_name' => 'Card (audit)']);

        $expected = [
            ['handover.initiate', 'cash', $s->id], ['handover.complete', 'cash', $v->id], ['handover.mismatch', 'cash', $v->id],
            ['cash.closing.submit', 'cash', $v->id], ['cash.discrepancy.resolve', 'cash', $admin->id],
            ['expense.submit', 'expenses', $v->id], ['expense.submit', 'expenses', $v->id], ['expense.approve', 'expenses', $admin->id], ['expense.reject', 'expenses', $admin->id],
            ['supplier.payment.record', 'purchasing', $admin->id], ['supplier.payment.confirm', 'purchasing', $admin->id], ['supplier.payment.reverse', 'purchasing', $admin->id],
            ['cash.account.opening_balance', 'cash', $admin->id], ['payment_method.update', 'catalog', $admin->id],
        ];

        foreach ($expected as [$action, $category, $actor]) {
            $rows = AuditLog::where('action', $action);

            expect($rows->count())->toBeGreaterThan(0, "{$action} audited")
                ->and($rows->where('category', '!=', $category)->count())->toBe(0, "{$action} category")
                ->and($rows->where('user_id', '!=', $actor)->count())->toBe(0, "{$action} actor attribution");
        }

        // ROLLBACK ATOMICITY: a forced failure inside the closing submit (the
        // duplicate backstop path) writes no audit row; a refused expense
        // approval (already approved) writes none; a refused payment
        // reversal (a draft) writes none.
        $auditsBefore = AuditLog::count();

        try {
            $this->closings->submit($this->b1, $v, '2026-12-20', 0);
            $this->fail('a same-day duplicate must refuse');
        } catch (CashClosingException) {
            // named
        }

        try {
            $this->expenses->approve($expense->fresh(), $admin);
        } catch (ExpenseException) {
            // named
        }

        try {
            $this->payments->reverse($this->payments->record($admin, $supplier, null, 50, 'cash', now()->toDateString())['payment']->fresh(), $admin, 'draft');
        } catch (SupplierPaymentException) {
            // named
        }

        expect(AuditLog::count())->toBe($auditsBefore + 1, 'only the refused reversal\'s own record audit was written (the draft record is a real action); the refused closing/approval/reversal wrote nothing');
    });
});

/*
|--------------------------------------------------------------------------
| 7. Sensitive data
|--------------------------------------------------------------------------
*/

describe('sensitive data — sweep across every Phase 6 screen', function () {
    it('supplier data and costs never reach a non-admin Phase 6 screen; the private evidence path never leaks; cross-branch balances never leak', function () {
        p6At(P6_DAY_1);
        $s = $this->salesperson;
        $v = $this->supervisor;
        $other = supervisor($this->b2);

        $supplier = Supplier::factory()->create(['name' => 'ZZSensitiveSupplierZZ', 'contact_person' => 'ZZContactZZ']);
        p6ReceivedPurchase($supplier, 777.77, 3, $this->admin);
        Garment::query()->update(['purchase_cost' => 777.77]);

        p6Sale($s, $this->b1, 1234);
        $handover = $this->handovers->initiate($s, $v, 1234);
        $this->handovers->receive($handover->fresh(), $v, 1200);
        $closing = $this->closings->submit($this->b1, $v, '2026-12-20', 1100);
        $expense = $this->expenses->submit($v, $this->b1, expenseHead('Rent'), 100, '2026-12-20', 'sweep', UploadedFile::fake()->image('e.jpg'));
        $account = p6SalespersonAccount($s);

        // Supervisor (B1) — every screen they may open.
        $supervisorPaths = [
            route('cash.handovers.index'), route('cash.handovers.create'), route('cash.handovers.show', $handover),
            route('cash.closings.index'), route('cash.closings.create'), route('cash.closings.show', $closing),
            route('cash.accounts.index'), route('cash.accounts.ledger', $account), route('cash.accounts.ledger', p6BranchAccount($this->b1)),
            route('expenses.index'), route('expenses.create'), route('expenses.show', $expense),
        ];

        foreach ($supervisorPaths as $path) {
            $html = $this->actingAs($v)->get($path)->getContent();

            expect($html)->not->toContain('ZZSensitiveSupplierZZ', "supplier leaked on {$path}")
                ->not->toContain('ZZContactZZ', "supplier contact leaked on {$path}")
                ->not->toContain('777.77', "cost leaked on {$path}")
                ->not->toContain('purchase_cost', "cost key leaked on {$path}")
                ->not->toContain('total_cost', "cost column leaked on {$path}")
                ->not->toContain(storage_path(), "the private evidence path leaked on {$path}");
        }

        // The salesperson: their own handover screens — no other balances.
        $salesPaths = [route('cash.handovers.index'), route('cash.handovers.create'), route('cash.handovers.show', $handover), route('expenses.evidence', $expense)];

        foreach ($salesPaths as $path) {
            $html = $this->actingAs($s)->get($path)->getContent();

            expect($html)->not->toContain('ZZSensitiveSupplierZZ')->not->toContain('777.77');
        }

        // The evidence download: a 403 body for a stranger carries no path.
        $stranger = $this->actingAs(salesperson($this->b2))->get(route('expenses.evidence', $expense));

        expect($stranger->status())->toBe(403)
            ->and($stranger->getContent())->not->toContain(storage_path())
            ->not->toContain('expenses/');

        // Cross-branch balances: the B2 supervisor's browser never shows B1's numbers.
        $b2Html = $this->actingAs($other)->get(route('cash.accounts.index'))->getContent();

        expect($b2Html)->not->toContain(number_format((float) p6BranchAccount($this->b1)->current_balance, 2), 'the B1 drawer balance leaked into the B2 browser')
            ->not->toContain($s->full_name ?? $s->username, 'the B1 salesperson leaked into the B2 browser');
    });
});

/*
|--------------------------------------------------------------------------
| 8. ADR-018 — date rules
|--------------------------------------------------------------------------
*/

describe('ADR-018 — date rules', function () {
    it('the handover list pins non-admins to TODAY (a crafted wide window is ignored); the closing history and the ledger replay allow any date', function () {
        p6At('2026-12-20 10:00:00');
        $s = $this->salesperson;
        $v = $this->supervisor;
        p6Sale($s, $this->b1, 1000);
        $yesterdayHandover = $this->handovers->initiate($s, $v, 1000);

        p6At('2026-12-21 10:00:00');
        p6Sale($s, $this->b1, 500);
        $todayHandover = $this->handovers->initiate($s, $v, 500);

        auth()->login($v);

        Livewire::test(CashHandoverList::class)
            ->set('dateFrom', '2026-01-01')
            ->set('dateTo', '2026-12-31')
            ->assertViewHas('handovers', fn ($page) => $page->getCollection()->pluck('id')->all() === [$todayHandover->id], 'pinned to today — the crafted window ignored');

        auth()->logout();

        // The closing history and the ledger are transactional searches: any date.
        $this->closings->submit($this->b1, $v, '2026-12-21', 0);

        auth()->login($v);

        Livewire::test(CashClosingList::class)
            ->set('dateFrom', '2026-12-20')
            ->set('dateTo', '2026-12-20')
            ->assertViewHas('closings', fn ($page) => $page->total() === 0, 'the history filters by any date (an empty day is an honest empty list)')
            ->set('dateFrom', '2026-12-21')
            ->set('dateTo', '2026-12-21')
            ->assertViewHas('closings', fn ($page) => $page->total() === 1);

        auth()->logout();
    });

    it('the app-timezone day window — with the DB session running UTC, a Dhaka 23:50 row is in the day and a Dhaka 00:10 next-day row is out (the 5.9 lesson applied to money)', function () {
        $drawer = p6BranchAccount($this->b1);
        $s = $this->salesperson;
        $v = $this->supervisor;

        DB::statement("set timezone to 'UTC'");

        try {
            // Dhaka 2026-12-20 23:50 (= UTC 17:50) — inside the day.
            p6At('2026-12-20 23:50:00');
            p6Sale($s, $this->b1, 100);
            $h1 = $this->handovers->initiate($s, $v, 100);
            $this->handovers->receive($h1->fresh(), $v, 100);

            // Dhaka 2026-12-21 00:10 (= UTC 18:10 on the 20th) — OUT of the day.
            p6At('2026-12-21 00:10:00');
            p6Sale($s, $this->b1, 7);
            $h2 = $this->handovers->initiate($s, $v, 7);
            $this->handovers->receive($h2->fresh(), $v, 7);

            $expected = $this->closings->computeExpected($this->b1, '2026-12-20');

            expect((float) $expected['handover_in'])->toBe(100.0, 'the UTC-evening boundary is computed in Asia/Dhaka, never by the DB session clock')
                ->and((float) $expected['expected_closing_cash'])->toBe(100.0)
                ->and($this->queries->dayLedger($drawer, '2026-12-20')->count())->toBe(1, 'the replay uses the same window');

            $next = $this->closings->computeExpected($this->b1, '2026-12-21');
            expect((float) $next['expected_closing_cash'])->toBe(7.0);
        } finally {
            DB::statement("set timezone to 'Asia/Dhaka'");
        }
    });
});

/*
|--------------------------------------------------------------------------
| 9. Fiscal-year gates + the money-only rule
|--------------------------------------------------------------------------
*/

describe('fiscal-year gates', function () {
    it('EXP and SPAY carry the current FY prefix; a closed FY refuses expense submission and payment recording by name', function () {
        p6At(P6_DAY_1);
        $fy = FiscalYear::active()->first();
        $v = $this->supervisor;

        $expense = $this->expenses->submit($v, $this->b1, expenseHead('Rent'), 100, '2026-12-20', 'fy');
        expect($expense->expense_number)->toBe('EXP-'.$fy->serial_prefix.'-00001');

        $supplier = Supplier::factory()->create();
        $payment = $this->payments->record($this->admin, $supplier, null, 100, 'cash', '2026-12-20')['payment'];
        expect($payment->payment_number)->toBe('SPAY-'.$fy->serial_prefix.'-00001');

        FiscalYear::create(['name' => 'FY 24_25', 'start_date' => '2024-07-01', 'end_date' => '2025-06-30', 'serial_prefix' => '24', 'current_serial_sequence' => 0, 'is_active' => false, 'is_closed' => true]);

        try {
            $this->expenses->submit($v, $this->b1, expenseHead('Rent'), 100, '2024-08-15', 'closed');
            $this->fail('a closed-FY expense must be refused');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('closed fiscal year');
        }

        try {
            $this->payments->record($this->admin, $supplier, null, 100, 'cash', '2024-08-15');
            $this->fail('a closed-FY payment must be refused');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('closed fiscal year');
        }
    });

    it('ZERO garment movements across the whole cash vertical — the money-only phase registers no movement type', function () {
        p6At(P6_DAY_1);
        $s = $this->salesperson;
        $v = $this->supervisor;

        $before = InventoryMovement::count();

        p6Sale($s, $this->b1, 1000);
        $salesMovements = InventoryMovement::count() - $before; // exactly the sale's
        $typesBefore = InventoryMovement::query()->distinct()->pluck('movement_type')->sort()->values()->all(); // the sale's type IS the baseline

        $handover = $this->handovers->initiate($s, $v, 1000);
        $this->handovers->receive($handover->fresh(), $v, 1000);
        $this->closings->submit($this->b1, $v, '2026-12-20', 1000);
        $this->expenses->submit($v, $this->b1, expenseHead('Rent'), 100, '2026-12-20', 'x', null, Expense::PAID_FROM_DRAWER);
        app(CashAccountService::class)->postOpeningBalance($this->admin, p6BranchAccount($this->b1), 10, 'x');

        expect(InventoryMovement::count())->toBe($before + $salesMovements, 'no handover / closing / expense / opening-balance wrote a movement')
            ->and(InventoryMovement::query()->distinct()->pluck('movement_type')->sort()->values()->all())->toBe($typesBefore, 'no new movement type');
    });
});

/*
|--------------------------------------------------------------------------
| 10. Performance — docs/06 targets
|--------------------------------------------------------------------------
*/

describe('performance — docs/06 targets', function () {
    it('the balance and queue lookups complete under 200ms each on seeded data', function () {
        p6At(P6_DAY_1);
        $s = $this->salesperson;
        $v = $this->supervisor;

        foreach (range(1, 20) as $i) {
            p6Sale($s, $this->b1, 100 + $i);
        }

        $handover = $this->handovers->initiate($s, $v, 500);
        $this->handovers->receive($handover->fresh(), $v, 450);
        $this->closings->submit($this->b1, $v, '2026-12-20', 0);

        $start = hrtime(true);
        $balance = $this->queries->salespersonBalance($s);
        $elapsedMs = (hrtime(true) - $start) / 1e6;
        expect($elapsedMs)->toBeLessThan(200.0, "the balance lookup took {$elapsedMs}ms");

        $start = hrtime(true);
        $queue = $this->queries->pendingResolutions();
        $elapsedMs = (hrtime(true) - $start) / 1e6;
        expect($elapsedMs)->toBeLessThan(200.0, "the queue lookup took {$elapsedMs}ms")
            ->and($queue['handovers']->count())->toBe(1);
    });

    it('the closing computation completes under 500ms on a 1,000-row ledger day (docs/06 transaction target)', function () {
        $drawer = p6BranchAccount($this->b1);
        $actor = $this->admin->id;

        // 1,000 back-dated rows on the day — the honest shape (direct inserts,
        // explicit app-time stamps), the mirror kept consistent.
        $balance = (float) $drawer->current_balance;
        $rows = [];

        foreach (range(1, 1000) as $i) {
            $balance = round($balance + 10, 2);
            $rows[] = [
                'cash_account_id' => $drawer->id, 'transaction_type' => 'handover_in', 'amount' => 10, 'balance_after' => $balance,
                'reference_type' => 'cash_handover', 'reference_id' => $i, 'performed_by' => $actor,
                'performed_at' => '2026-12-20 '.str_pad((string) (($i - 1) % 24), 2, '0', STR_PAD_LEFT).':00:00', 'notes' => 'perf fixture',
            ];
        }

        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('cash_transactions')->insert($chunk);
        }

        CashAccount::query()->whereKey($drawer->id)->update(['current_balance' => $balance]);

        p6At('2026-12-20 18:00:00');

        $start = hrtime(true);
        $expected = $this->closings->computeExpected($this->b1, '2026-12-20');
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        expect($elapsedMs)->toBeLessThan(500.0, "the closing computation took {$elapsedMs}ms on a 1,000-row day — docs/06 target is < 500ms")
            ->and((float) $expected['handover_in'])->toBe(10000.0)
            ->and((float) $expected['expected_closing_cash'])->toBe(10000.0);

        $start = hrtime(true);
        $this->closings->submit($this->b1, $this->supervisor, '2026-12-20', 10000);
        $elapsedMs = (hrtime(true) - $start) / 1e6;
        expect($elapsedMs)->toBeLessThan(500.0, "the closing submit took {$elapsedMs}ms");
    });

    it('the handover and closing lists render with a bounded query count on seeded data — no N+1 — and the index backstops are present', function () {
        p6At(P6_DAY_1);
        $s = $this->salesperson;
        $v = $this->supervisor;

        foreach (range(1, 12) as $i) {
            p6Sale($s, $this->b1, 100 + $i);
            $h = $this->handovers->initiate($s, $v, 100 + $i);
            $this->handovers->receive($h->fresh(), $v, 100 + $i);
        }

        // One closing per branch per day — the list needs one, not twelve.
        $this->closings->submit($this->b1, $v, '2026-12-20', 0);

        auth()->login($v);

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        $this->get(route('cash.handovers.index'))->assertStatus(200);
        $handoverQueries = count($queries);

        $queries = [];
        $this->get(route('cash.closings.index'))->assertStatus(200);
        $closingQueries = count($queries);

        auth()->logout();

        expect($handoverQueries)->toBeLessThan(40, "the handover list ran {$handoverQueries} queries — eager loading missing")
            ->and($closingQueries)->toBeLessThan(40, "the closing list ran {$closingQueries} queries — eager loading missing");

        // The index backstops (docs/24 §5.1 binding plan).
        $indexes = collect(DB::select("select indexname from pg_indexes where schemaname = 'public'"))->pluck('indexname')->all();

        foreach (['cash_closings_branch_date_unique', 'idx_cash_closings_status', 'idx_cash_handovers_branch_status', 'idx_supplier_payments_dup_check', 'idx_expenses_branch_date', 'idx_expenses_status', 'idx_cash_tx_account'] as $index) {
            expect(in_array($index, $indexes, true))->toBeTrue("the binding index {$index} is missing");
        }
    });
});

/*
|--------------------------------------------------------------------------
| 11. Contention suite consolidation
|--------------------------------------------------------------------------
*/

describe('contention suite consolidation', function () {
    it('the named Phase 6 contention suites are registered — the roadmap exit-criteria tests cannot be silently deleted', function () {
        foreach ([
            'tests/Concurrency/CashLedgerConcurrencyTest.php',
            'tests/Concurrency/CashHandoverConcurrencyTest.php',
            'tests/Concurrency/CashClosingConcurrencyTest.php',
            'tests/Concurrency/CashDiscrepancyConcurrencyTest.php',
            'tests/Concurrency/SaleCollectionConcurrencyTest.php',
            'tests/Concurrency/ExpenseApprovalConcurrencyTest.php',
            'tests/Concurrency/SupplierPaymentConcurrencyTest.php',
            'tests/Concurrency/Phase6CrossModuleContentionTest.php',
        ] as $file) {
            expect(file_exists(base_path($file)))->toBeTrue("the contention suite {$file} is missing");

            $source = file_get_contents(base_path($file));

            expect(str_contains($source, 'pgsql_alt'))->toBeTrue("{$file} must use the real two-connection harness")
                ->and(str_contains($source, '55P03'))->toBeTrue("{$file} must prove the lock-held serialization");
        }

        // The exactly-one-winner proofs, by name.
        expect(file_get_contents(base_path('tests/Concurrency/CashClosingConcurrencyTest.php')))->toContain('exactly one closing')
            ->and(file_get_contents(base_path('tests/Concurrency/CashHandoverConcurrencyTest.php')))->toContain('exactly one pair of legs')
            ->and(file_get_contents(base_path('tests/Concurrency/SupplierPaymentConcurrencyTest.php')))->toContain('exactly ONE debit')
            ->and(file_get_contents(base_path('tests/Concurrency/ExpenseApprovalConcurrencyTest.php')))->toContain('exactly ONE debit');
    });
});

/*
|--------------------------------------------------------------------------
| 12. Documentation closure
|--------------------------------------------------------------------------
*/

describe('documentation closure — ADR cross-refs', function () {
    it('ADR-027/028/029/030 are cited from the Phase 6 code that implements them (a decision without citation is a lost decision)', function () {
        $listener = file_get_contents(base_path('app/Modules/Cash/Listeners/SaleCollectionListener.php'));
        $closing = file_get_contents(base_path('app/Modules/Cash/Services/CashClosingService.php'));
        $discrepancy = file_get_contents(base_path('app/Modules/Cash/Services/CashDiscrepancyService.php'));
        $payment = file_get_contents(base_path('app/Modules/Purchasing/Services/SupplierPaymentService.php'));
        $receiving = file_get_contents(base_path('app/Modules/Purchasing/Services/ReceivingService.php'));

        expect($listener)->toContain('ADR-027')
            ->and($closing)->toContain('ADR-028')
            ->and($discrepancy)->toContain('ADR-029')
            ->and($payment)->toContain('ADR-030')
            ->and($receiving)->toContain('ADR-030'); // the accrual cites the model it implements

        // ADR-021 (audit inside / events after) + ADR-025 (never refused for balance) are cited where consumed.
        expect($closing)->toContain('ADR-021')->and($discrepancy)->toContain('ADR-021')->and($payment)->toContain('ADR-021')
            ->and($payment)->toContain('ADR-025');

        // The re-deferred anchors are recorded where they were parked.
        expect($closing)->toContain('@deferred(Phase 9)')
            ->and($listener)->toContain('@deferred(Phase 8)');

        // The ADR summary carries the four new rows.
        $adrs = file_get_contents(base_path('docs/10-architecture-decisions.md'));

        foreach (['ADR-027', 'ADR-028', 'ADR-029', 'ADR-030'] as $adr) {
            expect($adrs)->toContain("| {$adr} |");
        }
    });
});
