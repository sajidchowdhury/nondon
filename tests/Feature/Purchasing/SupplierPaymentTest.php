<?php

/*

|--------------------------------------------------------------------------
| Session 6.6 — SupplierPaymentService: WF-23 (record → confirm → reverse)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/23 §Session 6.6 gets a named test (the
| races live in tests/Concurrency/SupplierPaymentConcurrencyTest.php, the
| receiving accrual in tests/Feature/Purchasing/SupplierAccrualTest.php):
|
|  - SPAY NUMBERING: sequential within the FY (SPAY-YY-NNNNN, offset
|    9000008), restarting per FY; the CLOSED-FY refusal named.
|  - RECORD (WF-23 steps 1-6): the draft row (fields + app-side stamps),
|    CREATE-INERT (no cash row, no outstanding change), audit inside;
|    the validation refusals (zero amount, unknown/inactive rail,
|    reference required, malformed/overflow/future date, no FY, closed FY,
|    purchase-supplier mismatch, the credit-note damage-report rules); the
|    DUPLICATE DETECTION FLAGS never blocks (same supplier+amount+date among
|    CONFIRMED — flagged; a different amount or a mere draft — not flagged;
|    the flagged payment still confirms).
|  - CONFIRM (WF-23 step 7): outstanding −= |amount| under the supplier
|    lock; a POSITIVE payment writes ONE `supplier_payment` DEBIT on the
|    MAIN branch account (exact row, balance under the lock, NOT
|    balance-gated); status + confirmed_by/at; audit inside (outstanding
|    before/after, cash row); event after commit (cashPosted).
|  - CREDIT NOTES (decision 11): negative amount + damage-report linkage,
|    NO cash row, the SAME direction (outstanding −= |amount|), direction-
|    exact incl. going NEGATIVE (the supplier owes us), the same SPAY series.
|  - REVERSE (WF-23 step 9): the append-only counter-row (a payment's cash
|    leg reverses with an opposite `supplier_payment` row referencing the
|    original), outstanding restored the opposite way, the original →
|    `reversed` + reason with its money facts untouched; a credit note's
|    reversal writes no cash row; reason required; state guards; authority.
|  - IMMUTABILITY + the rule-11 type-set guard (exactly `supplier_payment`).
|
| Helpers are spm-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Events\SupplierPaymentConfirmed;
use App\Modules\Purchasing\Events\SupplierPaymentReversed;
use App\Modules\Purchasing\Exceptions\SupplierPaymentException;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Purchasing\Services\ReceivingService;
use App\Modules\Purchasing\Services\SupplierPaymentNumberService;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use App\Modules\Purchasing\Services\SupplierService;
use App\Modules\Sales\Models\PaymentMethod;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->service = app(SupplierPaymentService::class);
    $this->numbers = app(SupplierPaymentNumberService::class);
    $this->admin = adminUser();
    $this->today = now()->toDateString();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, spm-prefixed)
|--------------------------------------------------------------------------
*/

/** The Main Branch's cash account — where supplier payments leave from. */
function spmMainAccount(): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', Branch::where('type', 'main')->firstOrFail()->id)
        ->firstOrFail();
}

/**
 * A supplier owed money through the REAL chain: a confirmed purchase whose
 * goods are received (the 6.6 accrual books Σ received × unit_cost).
 *
 * @return array{0: Supplier, 1: Purchase}
 */
function spmOwedSupplier(float $unitCost = 250, int $ordered = 20, ?int $received = null): array
{
    $admin = adminUser();
    test()->actingAs($admin);

    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create();
    $fiscalYear = FiscalYear::active()->first();

    $purchasing = app(PurchasingService::class);
    $purchase = $purchasing->createPurchase([
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fiscalYear->id,
        'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $product->id, 'ordered_quantity' => $ordered, 'unit_cost' => $unitCost]],
    ]);
    $purchasing->confirmPurchase($purchase);

    $purchase = $purchase->fresh('items');
    app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => $received ?? $ordered], $admin);

    return [$supplier->fresh(), $purchase->fresh('items')];
}

/** A recorded DRAFT payment through the REAL service (cash, referenced). */
function spmDraft(SupplierPaymentService $service, User $admin, Supplier $supplier, float $amount, ?string $date = null, string $method = 'bank_transfer', ?string $dateOverride = null): SupplierPayment
{
    return $service->record($admin, $supplier, null, $amount, $method, $dateOverride ?? $date ?? now()->toDateString(), 'TRX-SPM-'.uniqid(), 'spm fixture')['payment'];
}

/** A supplier-return damage report for the credit-note linkage (a REAL row). */
function spmDamageReport(): DamageReport
{
    $branch = Branch::where('code', 'B1')->first();
    $product = Product::factory()->create();
    $garment = Garment::factory()->available()->atBranch($branch)->forProduct($product)->create();

    return DamageReport::create([
        'report_number' => 'DMG-TEST-'.uniqid(),
        'garment_id' => $garment->id,
        'branch_id' => $branch->id,
        'reported_by' => adminUser()->id,
        'reported_at' => now(),
        'damage_description' => 'Torn seam — supplier return fixture',
        'status' => 'pending',
    ]);
}

/** The global set of transaction types currently in the ledger. */
function spmLedgerTypeSet(): array
{
    return CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
}

/*
|--------------------------------------------------------------------------
| SPAY numbering
|--------------------------------------------------------------------------
*/

describe('SPAY numbering — SupplierPaymentNumberService (offset 9000008)', function () {
    it('is sequential within the fiscal year and RESTARTS per fiscal year — SPAY-YY-NNNNN', function () {
        $fy = FiscalYear::active()->first();

        $first = DB::transaction(fn () => $this->numbers->generateNextPaymentNumber($fy));
        $second = DB::transaction(fn () => $this->numbers->generateNextPaymentNumber($fy));

        expect($first)->toBe('SPAY-'.$fy->serial_prefix.'-00001')
            ->and($second)->toBe('SPAY-'.$fy->serial_prefix.'-00002')
            ->and(DB::table('document_sequences')->where('fiscal_year_id', $fy->id)->where('doc_type', 'supplier_payment')->value('current_seq'))->toBe(2);

        $next = FiscalYear::create([
            'name' => 'FY 27_28', 'start_date' => '2027-07-01', 'end_date' => '2028-06-30', 'serial_prefix' => '27',
            'current_serial_sequence' => 0, 'is_active' => false, 'is_closed' => false,
        ]);

        expect(DB::transaction(fn () => $this->numbers->generateNextPaymentNumber($next)))->toBe('SPAY-27-00001', 'FY-scoped — restarts each July');
    });

    it('refuses a CLOSED fiscal year with the named message — before any row is written', function () {
        FiscalYear::create([
            'name' => 'FY 24_25', 'start_date' => '2024-07-01', 'end_date' => '2025-06-30', 'serial_prefix' => '24',
            'current_serial_sequence' => 0, 'is_active' => false, 'is_closed' => true,
        ]);

        $supplier = Supplier::factory()->create();

        try {
            $this->service->record($this->admin, $supplier, null, 100, 'cash', '2024-08-15');
            $this->fail('a closed-FY payment must be refused');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('closed fiscal year')
                ->toContain('FY 24_25');
        }

        expect(SupplierPayment::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| record — WF-23 steps 1-6
|--------------------------------------------------------------------------
*/

describe('record — the draft payment', function () {
    it('creates the draft with the SPAY number and app-side stamps — create-inert: no cash row, no outstanding change — audit inside', function () {
        [$supplier, $purchase] = spmOwedSupplier(250, 20);

        expect((float) $supplier->outstanding_balance)->toBe(5000.0);

        $cashBefore = CashTransaction::count();

        $result = $this->service->record($this->admin, $supplier, $purchase, 2000, 'bank_transfer', $this->today, 'BANK-REF-77', 'first installment');

        $payment = $result['payment'];
        $fy = FiscalYear::active()->first();

        expect($result['possible_duplicate'])->toBeNull()
            ->and($payment->status)->toBe(SupplierPayment::STATUS_DRAFT)
            ->and($payment->payment_number)->toBe('SPAY-'.$fy->serial_prefix.'-00001')
            ->and((int) $payment->supplier_id)->toBe((int) $supplier->id)
            ->and((int) $payment->purchase_id)->toBe((int) $purchase->id)
            ->and((float) $payment->amount)->toBe(2000.0)
            ->and($payment->payment_method)->toBe('bank_transfer')
            ->and($payment->reference_number)->toBe('BANK-REF-77')
            ->and($payment->payment_date->toDateString())->toBe($this->today)
            ->and((int) $payment->recorded_by)->toBe((int) $this->admin->id)
            ->and($payment->created_at)->not->toBeNull()
            ->and($payment->confirmed_by)->toBeNull()
            ->and($payment->needs_review)->toBeFalse()
            ->and($payment->damage_report_id)->toBeNull()
            ->and(CashTransaction::count())->toBe($cashBefore, 'CREATE-INERT — the money event is the confirm')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(5000.0, 'the outstanding is untouched by a draft');

        $audit = AuditLog::where('action', 'supplier.payment.record')->firstOrFail();

        expect($audit->category)->toBe('purchasing')
            ->and($audit->reference_type)->toBe('supplier_payment')
            ->and((int) $audit->reference_id)->toBe((int) $payment->id)
            ->and((int) $audit->user_id)->toBe((int) $this->admin->id)
            ->and($audit->reason)->toBe('first installment')
            ->and($audit->new_values['kind'])->toBe('payment')
            ->and($audit->new_values['needs_review'])->toBeFalse()
            ->and((float) $audit->new_values['amount'])->toBe(2000.0);
    });

    it('refuses the malformed inputs by name — zero amount, unknown/inactive rail, missing reference, bad/future/no-FY/closed-FY dates, a purchase of another supplier — writing nothing', function () {
        [$supplier] = spmOwedSupplier(250, 4);
        $other = Supplier::factory()->create();
        $rowsBefore = SupplierPayment::count();

        $cases = [
            'zero amount' => fn () => $this->service->record($this->admin, $supplier, null, 0, 'cash', $this->today),
            'unknown rail' => fn () => $this->service->record($this->admin, $supplier, null, 100, 'paypal', $this->today),
            'reference required' => fn () => $this->service->record($this->admin, $supplier, null, 100, 'bkash', $this->today, '  '),
            'malformed date' => fn () => $this->service->record($this->admin, $supplier, null, 100, 'cash', 'nope'),
            'overflow date' => fn () => $this->service->record($this->admin, $supplier, null, 100, 'cash', '2026-02-31'),
            'future date' => fn () => $this->service->record($this->admin, $supplier, null, 100, 'cash', now()->addDay()->toDateString()),
            'no fiscal year' => fn () => $this->service->record($this->admin, $supplier, null, 100, 'cash', '2000-01-01'),
        ];

        foreach ($cases as $label => $attempt) {
            try {
                $attempt();
                $this->fail("{$label} must be refused");
            } catch (SupplierPaymentException $e) {
                expect($e->getMessage())->toBeString();
            }
        }

        // An inactive rail (soft-deactivated, still resolvable).
        $method = PaymentMethod::findByName('card');
        $method->update(['is_active' => false]);

        try {
            $this->service->record($this->admin, $supplier, null, 100, 'card', $this->today, 'CARD-1');
            $this->fail('an inactive rail must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('deactivated');
        }

        // A purchase of ANOTHER supplier.
        [, $purchase] = spmOwedSupplier(100, 2);

        try {
            $this->service->record($this->admin, $other, $purchase, 100, 'cash', $this->today);
            $this->fail('a purchase of another supplier must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('does not belong to supplier #'.$other->id);
        }

        expect(SupplierPayment::count())->toBe($rowsBefore)
            ->and(AuditLog::where('action', 'supplier.payment.record')->count())->toBe(0);
    });

    it('DUPLICATE DETECTION FLAGS, never blocks: a confirmed (supplier, amount, date) match sets needs_review; a different amount or a mere draft does not; the flagged payment still confirms', function () {
        [$supplier] = spmOwedSupplier(250, 40); // owed 10,000

        $first = spmDraft($this->service, $this->admin, $supplier, 2000);
        $this->service->confirm($first->fresh(), $this->admin);

        // A second same-day/same-amount payment → FLAGGED, with the duplicate named.
        $second = $this->service->record($this->admin, $supplier, null, 2000, 'cash', $this->today);

        expect($second['payment']->needs_review)->toBeTrue()
            ->and($second['possible_duplicate']->id)->toBe($first->id)
            ->and($second['payment']->status)->toBe(SupplierPayment::STATUS_DRAFT, 'flagged — NOT blocked');

        // A different amount on the same day → not flagged.
        $different = $this->service->record($this->admin, $supplier, null, 1500, 'cash', $this->today);
        expect($different['payment']->needs_review)->toBeFalse()->and($different['possible_duplicate'])->toBeNull();

        // A mere DRAFT with the same (supplier, amount, date) → not flagged (only CONFIRMED counts).
        $draftA = $this->service->record($this->admin, $supplier, null, 750, 'cash', $this->today);
        $draftB = $this->service->record($this->admin, $supplier, null, 750, 'cash', $this->today);
        expect($draftB['payment']->needs_review)->toBeFalse('a draft is not a settled money movement');

        // The flagged payment still confirms — two legitimate installments exist.
        $confirmed = $this->service->confirm($second['payment']->fresh(), $this->admin);

        expect($confirmed['payment']->status)->toBe(SupplierPayment::STATUS_CONFIRMED)
            ->and($confirmed['payment']->needs_review)->toBeTrue('the flag stays on the record for the audit trail')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(6000.0, '10,000 − 2,000 − 2,000: both installments settled');
    });

    it('the credit-note damage-report rules: a positive payment carries NO report; a credit note may link a REAL report only', function () {
        [$supplier] = spmOwedSupplier(250, 20);
        $report = spmDamageReport();

        try {
            $this->service->record($this->admin, $supplier, null, 500, 'cash', $this->today, null, null, $report->id);
            $this->fail('a positive payment with a damage report must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('POSITIVE payment cannot link a damage report');
        }

        try {
            $this->service->record($this->admin, $supplier, null, -500, 'cash', $this->today, null, null, 999999);
            $this->fail('a credit note linking a missing report must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('does not exist');
        }

        $credit = $this->service->record($this->admin, $supplier, null, -500, 'cash', $this->today, null, 'supplier return', $report->id)['payment'];

        expect($credit->damage_report_id)->toBe($report->id)
            ->and($credit->isCreditNote())->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| confirm — WF-23 step 7, the money event
|--------------------------------------------------------------------------
*/

describe('confirm — outstanding settlement + the MAIN-branch debit', function () {
    it('settles the outstanding by |amount| and writes ONE supplier_payment debit on the MAIN branch account — audit inside, event after commit', function () {
        [$supplier] = spmOwedSupplier(250, 20); // owed 5,000
        $payment = spmDraft($this->service, $this->admin, $supplier, 2000);
        $main = spmMainAccount();

        // Fund the Main drawer the honest way so the debit chains off a balance.
        DB::table('cash_transactions')->insert([
            'cash_account_id' => $main->id, 'transaction_type' => 'opening_balance', 'amount' => 10000, 'balance_after' => 10000,
            'reference_type' => null, 'reference_id' => null, 'performed_by' => $this->admin->id, 'performed_at' => now(), 'notes' => 'spm fixture',
        ]);
        CashAccount::query()->whereKey($main->id)->update(['current_balance' => 10000]);

        Event::fake([SupplierPaymentConfirmed::class]);

        $result = $this->service->confirm($payment->fresh(), $this->admin);

        expect($result['outstanding_after'])->toBe(3000.0, '5,000 − 2,000')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(3000.0)
            ->and($result['payment']->status)->toBe(SupplierPayment::STATUS_CONFIRMED)
            ->and((int) $result['payment']->confirmed_by)->toBe((int) $this->admin->id)
            ->and($result['payment']->confirmed_at)->not->toBeNull()
            ->and($result['cash_row']->transaction_type)->toBe(CashTransaction::TYPE_SUPPLIER_PAYMENT)
            ->and((float) $result['cash_row']->amount)->toBe(-2000.0)
            ->and((float) $result['cash_row']->balance_after)->toBe(8000.0, '10,000 − 2,000 under the account lock')
            ->and($result['cash_row']->reference_type)->toBe('supplier_payment')
            ->and((int) $result['cash_row']->reference_id)->toBe((int) $payment->id)
            ->and((int) $result['cash_row']->cash_account_id)->toBe((int) $main->id, 'the money leaves MAIN BRANCH — where the admin pays')
            ->and((int) $result['cash_row']->performed_by)->toBe((int) $this->admin->id)
            ->and($result['cash_row']->notes)->toContain('bank_transfer')
            ->and(CashTransaction::where('reference_type', 'supplier_payment')->count())->toBe(1, 'exactly ONE debit')
            ->and((float) $main->fresh()->current_balance)->toBe(8000.0)
            ->and((float) $main->fresh()->current_balance)->toBe((float) CashTransaction::where('cash_account_id', $main->id)->sum('amount'), 'mirror == ledger');

        $audit = AuditLog::where('action', 'supplier.payment.confirm')->firstOrFail();

        expect($audit->category)->toBe('purchasing')
            ->and((int) $audit->user_id)->toBe((int) $this->admin->id)
            ->and($audit->new_values['kind'])->toBe('payment')
            ->and((float) $audit->new_values['outstanding_before'])->toBe(5000.0)
            ->and((float) $audit->new_values['outstanding_after'])->toBe(3000.0)
            ->and((int) $audit->new_values['cash_row_id'])->toBe((int) $result['cash_row']->id)
            ->and((float) $audit->new_values['balance_after'])->toBe(8000.0);

        Event::assertDispatchedTimes(SupplierPaymentConfirmed::class, 1);
        Event::assertDispatched(SupplierPaymentConfirmed::class, fn (SupplierPaymentConfirmed $e) => $e->paymentId === (int) $payment->id
            && $e->supplierId === (int) $supplier->id
            && $e->amount === 2000.0
            && $e->confirmedBy === (int) $this->admin->id
            && $e->cashPosted === true);
    });

    it('is NOT balance-gated (ADR-025): the Main drawer may go below zero, and the outstanding may go NEGATIVE (the supplier owes us)', function () {
        [$supplier] = spmOwedSupplier(250, 2); // owed 500
        $main = spmMainAccount();

        expect((float) $main->current_balance)->toBe(0.0);

        $result = $this->service->confirm(spmDraft($this->service, $this->admin, $supplier, 800)->fresh(), $this->admin);

        expect((float) $result['cash_row']->balance_after)->toBe(-800.0, 'a settlement fact — never refused for balance')
            ->and($result['outstanding_after'])->toBe(-300.0, 'paid more than owed: the supplier owes US (decision 10b — no floor check)');
    });

    it('refuses a re-confirm and a confirm-after-reverse by name — exactly one settlement ever', function () {
        [$supplier] = spmOwedSupplier(250, 20);
        $payment = spmDraft($this->service, $this->admin, $supplier, 1000);
        $this->service->confirm($payment->fresh(), $this->admin);

        try {
            $this->service->confirm($payment->fresh(), $this->admin);
            $this->fail('a second confirm must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('already confirmed')
                ->toContain($payment->payment_number);
        }

        $this->service->reverse($payment->fresh(), $this->admin, 'recorded against the wrong supplier');

        try {
            $this->service->confirm($payment->fresh(), $this->admin);
            $this->fail('confirming a reversed payment must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('already reversed');
        }

        expect(CashTransaction::where('reference_type', 'supplier_payment')->count())->toBe(2, 'the debit + its reversal counter-row — never a third');
    });

    it('is the admin\'s alone: every other role is refused by name for record, confirm and reverse — nothing written', function () {
        [$supplier] = spmOwedSupplier(250, 20);
        $payment = spmDraft($this->service, $this->admin, $supplier, 500);
        $confirmed = spmDraft($this->service, $this->admin, $supplier, 500);
        $this->service->confirm($confirmed->fresh(), $this->admin);

        $rowsBefore = CashTransaction::count();

        foreach (['branch supervisor' => supervisor(Branch::where('code', 'B1')->first()), 'salesperson' => salesperson(Branch::where('code', 'B1')->first()), 'online supervisor' => onlineSupervisor()] as $label => $actor) {
            try {
                $this->service->record($actor, $supplier, null, 100, 'cash', $this->today);
                $this->fail("{$label} must be refused (record)");
            } catch (SupplierPaymentException $e) {
                expect($e->getMessage())->toContain('supplier.payment.record permission');
            }

            try {
                $this->service->confirm($payment->fresh(), $actor);
                $this->fail("{$label} must be refused (confirm)");
            } catch (SupplierPaymentException $e) {
                expect($e->getMessage())->toContain('supplier.payment.record permission');
            }

            try {
                $this->service->reverse($confirmed->fresh(), $actor, 'nope');
                $this->fail("{$label} must be refused (reverse)");
            } catch (SupplierPaymentException $e) {
                expect($e->getMessage())->toContain('supplier.payment.record permission');
            }
        }

        expect($payment->fresh()->status)->toBe(SupplierPayment::STATUS_DRAFT)
            ->and($confirmed->fresh()->status)->toBe(SupplierPayment::STATUS_CONFIRMED)
            ->and(CashTransaction::count())->toBe($rowsBefore);
    });
});

/*
|--------------------------------------------------------------------------
| Credit notes — decision 11
|--------------------------------------------------------------------------
*/

describe('credit notes — the negative-amount payment', function () {
    it('confirms with NO cash row, settles the outstanding by |amount| (direction-exact) and may push it NEGATIVE — same SPAY series, damage-report linkage recorded', function () {
        [$supplier] = spmOwedSupplier(250, 20); // owed 5,000
        $report = spmDamageReport();
        $cashBefore = CashTransaction::count();

        $credit = $this->service->record($this->admin, $supplier, null, -300, 'cash', $this->today, null, 'defective stock returned', $report->id)['payment'];

        expect($credit->payment_number)->toBe('SPAY-'.FiscalYear::active()->first()->serial_prefix.'-00001', 'a credit note IS a payment document — the same series')
            ->and($credit->damage_report_id)->toBe($report->id);

        Event::fake([SupplierPaymentConfirmed::class]);

        $result = $this->service->confirm($credit->fresh(), $this->admin);

        expect($result['cash_row'])->toBeNull('NO cash row — no money physically moves on a supplier return')
            ->and(CashTransaction::count())->toBe($cashBefore)
            ->and($result['outstanding_after'])->toBe(4700.0, '5,000 − |−300|: what we owe DROPS — the supplier took goods back')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(4700.0);

        // A credit larger than the balance → NEGATIVE: the supplier owes us (decision 10b).
        $big = $this->service->record($this->admin, $supplier, null, -5000, 'cash', $this->today, null, 'full return')['payment'];
        $bigResult = $this->service->confirm($big->fresh(), $this->admin);

        expect($bigResult['outstanding_after'])->toBe(-300.0, '4,700 − 5,000: the supplier owes us 300 — deliberately')
            ->and($bigResult['cash_row'])->toBeNull();

        $audit = AuditLog::where('action', 'supplier.payment.confirm')->where('reference_id', $credit->id)->firstOrFail();

        expect($audit->new_values['kind'])->toBe('credit_note')
            ->and((int) $audit->new_values['damage_report_id'])->toBe($report->id)
            ->and($audit->new_values['cash_row_id'])->toBeNull();

        Event::assertDispatched(SupplierPaymentConfirmed::class, fn (SupplierPaymentConfirmed $e) => $e->paymentId === (int) $credit->id
            && $e->amount === -300.0
            && $e->cashPosted === false);
    });
});

/*
|--------------------------------------------------------------------------
| reverse — WF-23 step 9
|--------------------------------------------------------------------------
*/

describe('reverse — the append-only counter-row', function () {
    it('reverses a payment: an OPPOSITE supplier_payment row referencing the original, the outstanding restored, the original → reversed + reason with its money facts untouched', function () {
        [$supplier] = spmOwedSupplier(250, 20); // owed 5,000
        $main = spmMainAccount();

        DB::table('cash_transactions')->insert([
            'cash_account_id' => $main->id, 'transaction_type' => 'opening_balance', 'amount' => 10000, 'balance_after' => 10000,
            'reference_type' => null, 'reference_id' => null, 'performed_by' => $this->admin->id, 'performed_at' => now(), 'notes' => 'spm fixture',
        ]);
        CashAccount::query()->whereKey($main->id)->update(['current_balance' => 10000]);

        $payment = spmDraft($this->service, $this->admin, $supplier, 2000);
        $this->service->confirm($payment->fresh(), $this->admin);

        $before = $payment->fresh()->toArray();
        $beforeDate = $payment->fresh()->payment_date->toDateString();
        $debitBalanceAfter = (float) CashTransaction::where('reference_type', 'supplier_payment')->where('reference_id', $payment->id)->where('amount', '<', 0)->value('balance_after');

        expect($debitBalanceAfter)->toBe(8000.0)
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(3000.0);

        Event::fake([SupplierPaymentReversed::class]);

        $result = $this->service->reverse($payment->fresh(), $this->admin, 'Paid the wrong supplier by mistake');

        $rows = CashTransaction::where('reference_type', 'supplier_payment')->where('reference_id', $payment->id)->orderBy('id')->get();

        expect($rows)->toHaveCount(2, 'the debit + its counter-row — the ledger is append-only')
            ->and($rows->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([-2000.0, 2000.0], 'positive → credit: the opposite of the original')
            ->and((float) $result['counter_row']->balance_after)->toBe(10000.0, '8,000 + 2,000 — the Main drawer made whole')
            ->and($result['outstanding_after'])->toBe(5000.0, 'the settlement undone: we owe the 2,000 again')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(5000.0)
            ->and((float) $main->fresh()->current_balance)->toBe(10000.0)
            ->and((float) $main->fresh()->current_balance)->toBe((float) CashTransaction::where('cash_account_id', $main->id)->sum('amount'), 'mirror == ledger');

        $row = $payment->fresh();

        expect($row->status)->toBe(SupplierPayment::STATUS_REVERSED)
            ->and($row->reversal_reason)->toBe('Paid the wrong supplier by mistake')
            // THE IMMUTABILITY — every money fact and link untouched.
            ->and((float) $row->amount)->toBe((float) $before['amount'])
            ->and($row->payment_method)->toBe($before['payment_method'])
            ->and($row->payment_date->toDateString())->toBe($beforeDate)
            ->and($row->reference_number)->toBe($before['reference_number'])
            ->and((int) $row->confirmed_by)->toBe((int) $before['confirmed_by']);

        $audit = AuditLog::where('action', 'supplier.payment.reverse')->firstOrFail();

        expect($audit->reason)->toBe('Paid the wrong supplier by mistake')
            ->and((int) $audit->new_values['counter_row_id'])->toBe((int) $result['counter_row']->id)
            ->and((float) $audit->new_values['outstanding_before'])->toBe(3000.0)
            ->and((float) $audit->new_values['outstanding_after'])->toBe(5000.0);

        Event::assertDispatchedTimes(SupplierPaymentReversed::class, 1);
        Event::assertDispatched(SupplierPaymentReversed::class, fn (SupplierPaymentReversed $e) => $e->paymentId === (int) $payment->id
            && $e->counterRowId === (int) $result['counter_row']->id
            && $e->amount === 2000.0
            && $e->reversedBy === (int) $this->admin->id);
    });

    it('reverses a credit note with NO cash row — the outstanding reduction is undone (+|amount| owed again)', function () {
        [$supplier] = spmOwedSupplier(250, 20); // owed 5,000
        $credit = $this->service->record($this->admin, $supplier, null, -300, 'cash', $this->today)['payment'];
        $this->service->confirm($credit->fresh(), $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(4700.0);

        $cashBefore = CashTransaction::count();
        $result = $this->service->reverse($credit->fresh(), $this->admin, 'The return was cancelled — goods kept');

        expect($result['counter_row'])->toBeNull('no cash leg to reverse')
            ->and(CashTransaction::count())->toBe($cashBefore)
            ->and($result['outstanding_after'])->toBe(5000.0, 'the credit\'s reduction undone')
            ->and($credit->fresh()->status)->toBe(SupplierPayment::STATUS_REVERSED)
            ->and($credit->fresh()->reversal_reason)->toBe('The return was cancelled — goods kept');
    });

    it('requires a reason, refuses a DRAFT and an ALREADY-REVERSED payment by name — writing nothing', function () {
        [$supplier] = spmOwedSupplier(250, 20);
        $draft = spmDraft($this->service, $this->admin, $supplier, 500);

        try {
            $this->service->reverse($draft->fresh(), $this->admin, '   ');
            $this->fail('a blank reason must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('REASON is required');
        }

        try {
            $this->service->reverse($draft->fresh(), $this->admin, 'reason');
            $this->fail('reversing a draft must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('only a CONFIRMED payment can be reversed');
        }

        $confirmed = spmDraft($this->service, $this->admin, $supplier, 500);
        $this->service->confirm($confirmed->fresh(), $this->admin);
        $this->service->reverse($confirmed->fresh(), $this->admin, 'reasoned');

        try {
            $this->service->reverse($confirmed->fresh(), $this->admin, 'again');
            $this->fail('a second reversal must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('is reversed');
        }

        expect($draft->fresh()->status)->toBe(SupplierPayment::STATUS_DRAFT)
            ->and(AuditLog::where('action', 'supplier.payment.reverse')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| Immutability + the type-set guard + the live read
|--------------------------------------------------------------------------
*/

describe('immutability, the type-set guard and the live outstanding read', function () {
    it('the service exposes exactly record / confirm / reverse — no edit or delete path; the flow introduces ONLY supplier_payment rows', function () {
        $publicMethods = collect((new ReflectionClass(SupplierPaymentService::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->map(fn ($m) => $m->name)
            ->reject(fn ($m) => $m === '__construct')
            ->values()
            ->all();

        expect($publicMethods)->toBe(['record', 'confirm', 'reverse']);

        [$supplier] = spmOwedSupplier(250, 20);
        $payment = spmDraft($this->service, $this->admin, $supplier, 1000);

        $typesBefore = spmLedgerTypeSet();

        $this->service->confirm($payment->fresh(), $this->admin);
        $this->service->reverse($payment->fresh(), $this->admin, 'fixture');

        expect(array_values(array_diff(spmLedgerTypeSet(), $typesBefore)))->toBe([CashTransaction::TYPE_SUPPLIER_PAYMENT]);
    });

    it('SupplierService::getOutstandingBalance() now shows the LIVE number — accrued at receiving, settled at confirm, restored at reversal', function () {
        [$supplier] = spmOwedSupplier(250, 20);

        $reads = app(SupplierService::class);

        expect($reads->getOutstandingBalance($supplier->fresh()))->toBe(5000.0);

        $payment = spmDraft($this->service, $this->admin, $supplier, 1200);
        $this->service->confirm($payment->fresh(), $this->admin);

        expect($reads->getOutstandingBalance($supplier->fresh()))->toBe(3800.0);

        $this->service->reverse($payment->fresh(), $this->admin, 'fixture');

        expect($reads->getOutstandingBalance($supplier->fresh()))->toBe(5000.0);
    });
});
