<?php

/*
|--------------------------------------------------------------------------
| Session 5.4 — PhysicalReturnTest: the WF-10 physical-return core
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/19 §Session 5.4 gets a named test:
|
|  - MOVEMENT GOVERNANCE (rule 11): the `return_from_customer` registration
|    ([sold] → available) with the full transition battery — the allowed
|    from-status three-way, EVERY other status rejected with zero rows,
|    and the projection's reservation_reference_* clearing asserted
|    harmless (§3.7 decision 1 note, docs/20 §5.2);
|  - findOriginalSale: invoice / barcode / phone lookups (normalized,
|    merged-duplicate-resolved), the typed not-found / ambiguous failures,
|    cross-branch invisibility, zero purchase-cost data in candidates;
|  - initiatePhysicalReturn: the eligibility matrix (original branch,
|    SNAPSHOT window with the config-fake proof both directions,
|    duplicates at service AND raw-SQL 23505 level, garment-on-invoice,
|    draft/voided), the pending document's zero side effects, the audit
|    and the post-commit event;
|  - the approval state machine: within/above limit split with the NAMED
|    escalation error, admin above-limit, reject's durable record, branch
|    scope, zero cash/stock impact of approval;
|  - completePhysicalReturn: the atomic core — three-way restore, the
|    refund_disbursement debit under the account lock (balance_after
|    exact), refund-method rules (requires_reference honored), the
|    closed-FY gate, the data-drift whole-failure, the cash hand-off
|    guard (ONLY refund_disbursement rows), rolled-back completion leaves
|    NOTHING;
|  - the defective path: the WF-10 → WF-12 junction — two governed
|    movements (restore + damage), the auto-created DamageReport (number,
|    description carrying the return, the damage.report audit with the
|    return linkage, DamageReported after commit), the immediate block
|    re-asserted, mixed dispositions in ONE return, and the composed
|    report's equivalence with a floor report (it can be verified,
|    inspected, and dispositioned by the 5.3 machinery);
|  - partial returns across visits; exchange linkage (validations +
|    idempotency + the unlinked return standing alone);
|  - RET serials in the current fiscal year; the closed-FY completion
|    gate;
|  - ReturnLimitService (system_settings override, config fallback,
|    corrupted-value fallback, admin-only write, audited);
|  - the branch cash-account surface (one per active physical branch,
|    idempotent seeding, the UNIQUE backstop).
|
| Concurrency proofs live in tests/Concurrency/ReturnConcurrencyTest.php
| (the 4.1/4.8 split — RefreshDatabase's outer transaction would hide
| committed fixture rows from the second connection).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\SystemSetting;
use App\Modules\Returns\Events\ReturnCompleted;
use App\Modules\Returns\Events\ReturnInitiated;
use App\Modules\Returns\Events\ReturnRejected;
use App\Modules\Returns\Exceptions\AmbiguousSaleLookupException;
use App\Modules\Returns\Exceptions\OriginalSaleNotFoundException;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnLimitService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    // The refund-method rules (requires_reference) run PaymentMethod rows.
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->b3 = Branch::where('code', 'B3')->first();
    $this->main = Branch::where('type', 'main')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();

    $this->service = app(ReturnService::class);
    $this->movements = app(InventoryMovementService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (ret-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** A completed POS sale of $count garments at $branch, cash-paid. */
function retCompletedSale(Branch $branch, ?Product $product = null, int $count = 1, float $price = 1000): array
{
    // Always create the product WITH its active price row (the POS path
    // refuses a garment whose product has no active price).
    [$product] = productWithPrice($price, (float) max(0, $price / 2));
    $garments = collect();

    for ($i = 0; $i < $count; $i++) {
        $garments->push(availableGarmentAtBranch($branch, $product));
    }

    $seller = salesperson($branch);
    auth()->login($seller);

    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'items' => $garments->map(fn (Garment $g) => ['garment_id' => $g->id])->all(),
        'payments' => [['method' => 'cash', 'amount' => $price * $count]],
    ]);

    return [$invoice, $garments];
}

/** The full WF-10 chain up to approval: sale → initiate → approve. */
function retApprovedReturn(Branch $branch, int $count = 1, array $dispositions = [], ?User $initiator = null): array
{
    [$invoice, $garments] = retCompletedSale($branch, null, $count);
    $initiator ??= salesperson($branch);

    $service = app(ReturnService::class);
    $return = $service->initiatePhysicalReturn(
        $invoice,
        $garments->pluck('id')->all(),
        'Fixture return reason',
        $initiator,
        $dispositions,
    );

    $service->approveReturn($return, supervisor($branch));

    return [$return->fresh(['items']), $garments, $invoice];
}

/** The three-way assert on a return-referenced movement trail. */
function retExpectThreeWay(Garment $garment, string $type, string $fromStatus, string $toStatus, int $returnId): InventoryMovement
{
    $movement = InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', $type)
        ->where('reference_type', 'return')
        ->where('reference_id', $returnId)
        ->latest('id')->first();

    expect($movement)->not()->toBeNull("the {$type} movement is in the ledger")
        ->and($movement->from_status)->toBe($fromStatus)
        ->and($movement->to_status)->toBe($toStatus)
        ->and($garment->fresh()->current_status)->toBe($toStatus)
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($toStatus);

    return $movement;
}

/** The branch's cash account (type 'branch' — Session 5.4). */
function retBranchAccount(int $branchId): CashAccount
{
    return CashAccount::where('account_type', 'branch')->where('branch_id', $branchId)->firstOrFail();
}

/*
|--------------------------------------------------------------------------
| Movement governance — the Session 5.4 registration (rule 11)
|--------------------------------------------------------------------------
*/

describe('movement governance — return_from_customer ([sold] → available, rule 11)', function () {
    it('records return_from_customer on a sold garment — ledger + garment + projection three-way, reference chain intact', function () {
        $this->actingAs(User::factory()->create());
        // fresh(): the sale helper returns pre-sale instances — the ledger
        // truth is the committed row (sold).
        $garment = retCompletedSale($this->b1)[1][0]->fresh();

        $movement = $this->movements->record($garment, InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, [
            'reference_type' => 'return',
            'reference_id' => 4242,
        ]);

        expect($movement->from_status)->toBe(Garment::STATUS_SOLD)
            ->and($movement->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($movement->reference_type)->toBe('return')
            ->and($movement->reference_id)->toBe(4242)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garment->fresh()->canBeSold())->toBeTrue()
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    // Every OTHER status rejected with zero rows (the 3.12 shape).
    foreach (array_diff(Garment::STATUSES, [Garment::STATUS_SOLD]) as $status) {
        it("rejects return_from_customer on a {$status} garment — the status named, zero rows written", function () use ($status) {
            $this->actingAs(User::factory()->create());
            $garment = availableGarmentAtBranch($this->b1);

            if ($status !== Garment::STATUS_AVAILABLE) {
                $garment->update(['current_status' => $status]);
                GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => $status]);
            }

            $before = InventoryMovement::count();

            try {
                $this->movements->record($garment->fresh(), InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, []);
                $this->fail("return_from_customer on a {$status} garment must be rejected");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain($status)
                    ->and(InventoryMovement::count())->toBe($before, 'zero rows written')
                    ->and($garment->fresh()->current_status)->toBe($status, 'the garment untouched');
            }
        });
    }

    it('clears the projection reservation_reference_* harmlessly — a sold garment is never reserved (decision 1 note)', function () {
        [$return, $garments] = retApprovedReturn($this->b1);
        $garment = $garments[0];

        // Simulate a stale reservation reference on the projection (legacy
        // drift shape) — the return restore must CLEAR both, harmlessly.
        GarmentCurrentStock::where('garment_id', $garment->id)->update([
            'reservation_reference_type' => 'transfer_request',
            'reservation_reference_id' => 987,
        ]);

        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        $projection = GarmentCurrentStock::find($garment->id);

        expect($projection->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($projection->reservation_reference_type)->toBeNull()
            ->and($projection->reservation_reference_id)->toBeNull();
    });
});

/*
|--------------------------------------------------------------------------
| findOriginalSale — WF-10 step 1 (the three lookup rails)
|--------------------------------------------------------------------------
*/

describe('findOriginalSale — original-sale lookup (WF-10 step 1)', function () {
    it('finds a completed sale by invoice number', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        $found = $this->service->findOriginalSale($invoice->invoice_number, $this->b1);

        expect($found->id)->toBe($invoice->id)
            ->and($found->status)->toBe(SaleInvoice::STATUS_COMPLETED);
    });

    it('answers a draft invoice hit with the typed not-found failure, the status named', function () {
        $seller = salesperson($this->b1);
        auth()->login($seller);

        // A draft invoice: create the row directly (SaleService completes in
        // one step; the draft shape is what findOriginalSale must name).
        $invoice = SaleInvoice::create([
            'invoice_number' => 'INV-99-99999',
            'branch_id' => $this->b1->id,
            'salesperson_id' => $seller->id,
            'fiscal_year_id' => FiscalYear::active()->first()->id,
            'sale_type' => 'retail',
            'subtotal' => 0,
            'total_discount' => 0,
            'total_amount' => 0,
            'total_paid' => 0,
            'status' => SaleInvoice::STATUS_DRAFT,
        ]);

        try {
            $this->service->findOriginalSale('INV-99-99999', $this->b1);
            $this->fail('a draft invoice must not surface as a returnable sale');
        } catch (OriginalSaleNotFoundException $e) {
            expect($e->getMessage())->toContain('draft')
                ->and($e->toPayload()['lookup_type'])->toBe('invoice_number');
        }
    });

    it('finds the un-returned completed sale by garment barcode', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        $found = $this->service->findOriginalSale($garments[0]->barcode, $this->b1);

        expect($found->id)->toBe($invoice->id);
    });

    it('answers a barcode whose line is already returned with the typed not-found failure', function () {
        [$return, $garments, $invoice] = retApprovedReturn($this->b1);
        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        try {
            $this->service->findOriginalSale($garments[0]->barcode, $this->b1);
            $this->fail('a fully-returned garment must not surface as returnable');
        } catch (OriginalSaleNotFoundException $e) {
            expect($e->getMessage())->toContain('un-returned completed sale')
                ->and($e->toPayload()['lookup_type'])->toBe('barcode');
        }
    });

    it('finds a sale by customer phone — normalized (+880 variant) and merged-duplicate-resolved', function () {
        // The primary customer's sale; looked up with the country-code
        // variant of the same phone.
        [$invoice] = retCompletedSale($this->b1);
        $customer = Customer::factory()->create(['phone' => '01712345678']);
        $invoice->update(['customer_id' => $customer->id]);

        $found = $this->service->findOriginalSale('+880 1712-345678', $this->b1);

        expect($found->id)->toBe($invoice->id);

        // The merged-duplicate shape: a second customer row (its own phone)
        // merged INTO the primary resolves to the primary — the duplicate's
        // phone finds the primary's sales (the merge flow reassigns sales
        // to the primary; CustomerService::merge's documented behavior).
        $duplicate = Customer::factory()->create([
            'phone' => '01799999999',
            'is_active' => false,
            'merged_into_id' => $customer->id,
        ]);

        $found2 = $this->service->findOriginalSale('01799999999', $this->b1);

        expect($found2->id)->toBe($invoice->id, 'the merged duplicate resolves to the primary sales');
        expect($duplicate->isMerged())->toBeTrue();
    });

    it('answers a multi-invoice phone lookup with the typed ambiguous failure carrying lightweight candidates (no cost data)', function () {
        [$invoice1] = retCompletedSale($this->b1, null, 1, 1000);
        [$invoice2] = retCompletedSale($this->b1, null, 1, 1200);

        $customer = Customer::factory()->create(['phone' => '01712345678']);
        $invoice1->update(['customer_id' => $customer->id]);
        $invoice2->update(['customer_id' => $customer->id]);

        try {
            $this->service->findOriginalSale('01712345678', $this->b1);
            $this->fail('a multi-invoice phone must be ambiguous, not silently resolved');
        } catch (AmbiguousSaleLookupException $e) {
            $payload = $e->toPayload();

            expect($payload['code'])->toBe('original_sale_ambiguous')
                ->and(count($payload['candidates']))->toBe(2)
                ->and(collect($payload['candidates'])->pluck('invoice_number'))
                ->toContain($invoice1->invoice_number)->toContain($invoice2->invoice_number)
                // The 5.5 candidate display discipline: NO cost/supplier keys.
                ->and(collect($payload['candidates'][0])->keys()->toArray())
                ->toEqual(['id', 'invoice_number', 'completed_at', 'total_amount']);
        }
    });

    it('hides cross-branch sales from the lookup (BRD §11.1 — invisible, not merely rejected)', function () {
        [$invoice] = retCompletedSale($this->b2); // a B2 sale

        try {
            $this->service->findOriginalSale($invoice->invoice_number, $this->b1);
            $this->fail('a cross-branch sale must be invisible to the B1 lookup');
        } catch (OriginalSaleNotFoundException $e) {
            expect($e->toPayload()['lookup_type'])->toBe('unknown');
        }
    });

    it('rejects an empty lookup with a named validation error', function () {
        try {
            $this->service->findOriginalSale('   ', $this->b1);
            $this->fail('an empty lookup must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['lookup'][0])->toContain('invoice number');
        }
    });
});

/*
|--------------------------------------------------------------------------
| initiatePhysicalReturn — WF-10 steps 1-3 (eligibility + pending doc)
|--------------------------------------------------------------------------
*/

describe('initiatePhysicalReturn — the eligibility matrix (every rule named)', function () {
    it('creates the pending document with immutable item prices and the server-side total; zero stock/cash side effects; audit + event after commit', function () {
        Event::fake([ReturnInitiated::class, ReturnCompleted::class]);

        [$invoice, $garments] = retCompletedSale($this->b1, null, 2, 1000);
        $initiator = salesperson($this->b1);

        // Session 6.3 (docs/23 §3.7 decision 1, ADR-027): the fixture's cash
        // POS sale posts its own `sale_collection` row — the zero-cash guard
        // below reads a baseline taken AFTER the sale (its row is legitimate
        // and must stay untouched).
        $cashRowsBefore = CashTransaction::count();

        $return = $this->service->initiatePhysicalReturn(
            $invoice,
            $garments->pluck('id')->all(),
            'Size did not fit',
            $initiator,
        );

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING)
            ->and($return->return_type)->toBe(SalesReturn::TYPE_PHYSICAL_POS)
            ->and($return->branch_id)->toBe($this->b1->id)
            ->and($return->processed_by)->toBe($initiator->id)
            ->and($return->customer_id)->toBe($invoice->customer_id)
            ->and((float) $return->total_refund_amount)->toBe(2000.0, 'server-side total, never client-trusted')
            ->and($return->return_number)->toMatch('/^RET-\d{2}-\d{5}$/')
            ->and($return->is_defective)->toBeFalse()
            ->and($return->items->pluck('refund_amount')->map(fn ($v) => (float) $v)->toArray())->toBe([1000.0, 1000.0])
            ->and($return->items->pluck('disposition')->unique()->toArray())->toBe([ReturnItem::DISPOSITION_RESTOCK]);

        // Zero side effects: garments still sold, no movement, no cash.
        foreach ($garments as $garment) {
            expect($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
                ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
        }

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe(0)
            ->and(CashTransaction::count())->toBe($cashRowsBefore, 'initiation wrote no cash row — the ledger is exactly what the sale left it');

        // Audit inside the transaction (category returns).
        $log = AuditLog::where('action', 'return.initiate')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('returns')
            ->and($log->reference_id)->toBe($return->id)
            ->and($log->user_id)->toBe($initiator->id)
            ->and((float) $log->new_values['total_refund_amount'])->toBe(2000.0);

        // The event fired exactly once, AFTER commit (the closure returned).
        Event::assertDispatchedTimes(ReturnInitiated::class, 1);
        Event::assertDispatched(ReturnInitiated::class, fn (ReturnInitiated $e) => $e->returnId === $return->id
            && $e->itemCount === 2
            && $e->isDefective === false);
    });

    it('rejects a cross-branch return with the named original-branch error (BRD §11.1)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        try {
            $this->service->initiatePhysicalReturn(
                $invoice,
                $garments->pluck('id')->all(),
                'reason',
                salesperson($this->b2), // a B2 initiator against a B1 sale
            );
            $this->fail('a cross-branch return must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['branch'][0])->toContain('original selling branch')
                ->and(SalesReturn::count())->toBe(0, 'zero rows written');
        }
    });

    it('rejects draft and voided invoices via canBeReturned with named statuses', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        $invoice->update(['status' => SaleInvoice::STATUS_VOID]);

        try {
            $this->service->initiatePhysicalReturn($invoice->fresh(), $garments->pluck('id')->all(), 'reason', salesperson($this->b1));
            $this->fail('a voided invoice must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['invoice'][0])->toContain('void');
        }
    });

    it('enforces the SNAPSHOT window: beyond 7 days rejected even when the CURRENT config is faked wider', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);

        // The sale happened 8 days ago (the snapshot carries 7 days).
        $invoice->update(['completed_at' => now()->subDays(8)]);

        // FAKE the current config wider — a faked present must NOT change a
        // past sale's window (the snapshot is the policy truth, BRD §11.1).
        config(['nondon.return_policy.return_period_days' => 30]);

        try {
            $this->service->initiatePhysicalReturn($invoice->fresh(), $garments->pluck('id')->all(), 'reason', salesperson($this->b1));
            $this->fail('a beyond-window return must be rejected despite the faked config');
        } catch (ValidationException $e) {
            expect($e->errors()['window'][0])->toContain('return window closed');
        }

        expect(SalesReturn::count())->toBe(0);
    });

    it('honors a WIDER snapshot window even when the current config is tighter (snapshot truth, both directions)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);

        // The snapshot carries 30 days; the sale is 10 days old.
        $invoice->update([
            'completed_at' => now()->subDays(10),
            'return_policy_snapshot' => array_merge($invoice->return_policy_snapshot, ['return_period_days' => 30]),
        ]);

        config(['nondon.return_policy.return_period_days' => 3]); // faked tighter

        $return = $this->service->initiatePhysicalReturn(
            $invoice->fresh(),
            $garments->pluck('id')->all(),
            'reason',
            salesperson($this->b1),
        );

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING);
    });

    it('rejects a duplicate return at the service level — the item named with the prior return', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);
        $initiator = salesperson($this->b1);

        $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'first', $initiator);

        try {
            $this->service->initiatePhysicalReturn($invoice->fresh(), $garments->pluck('id')->all(), 'second', $initiator);
            $this->fail('a duplicate return must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('already returned')
                ->and(SalesReturn::count())->toBe(1);
        }
    });

    it('rejects a duplicate return at the DB level — a raw-SQL second insert hits the partial-unique backstop (23505)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'first', salesperson($this->b1));

        $itemId = $return->items()->first()->sale_invoice_item_id;

        // A raw write bypassing every service guard — the INDEX is the truth.
        try {
            DB::statement(
                'insert into return_items (return_id, garment_id, sale_invoice_item_id, refund_amount, disposition, created_at) '
                .'values (?, ?, ?, 1000, \'restock\', now())',
                [$return->id + 1000000, $garments[0]->id, $itemId]
            );
            $this->fail('the partial unique backstop must reject the second insert');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23505');
        }
    });

    it('rejects a garment that is not on the invoice', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);
        [, $otherGarments] = retCompletedSale($this->b1);

        try {
            $this->service->initiatePhysicalReturn($invoice, [$otherGarments[0]->id], 'reason', salesperson($this->b1));
            $this->fail('a garment not on the invoice must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('not on invoice');
        }
    });

    it('rejects duplicate garment ids in one request and an empty request', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 2);

        try {
            $this->service->initiatePhysicalReturn($invoice, [$garments[0]->id, $garments[0]->id], 'reason', salesperson($this->b1));
            $this->fail('a duplicated garment id must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('only once');
        }

        try {
            $this->service->initiatePhysicalReturn($invoice, [], 'reason', salesperson($this->b1));
            $this->fail('an empty request must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('at least one');
        }
    });

    it('rejects an initiation-time disposition outside the restock|damaged vocabulary', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        try {
            $this->service->initiatePhysicalReturn(
                $invoice,
                $garments->pluck('id')->all(),
                'reason',
                salesperson($this->b1),
                [$garments[0]->id => 'clearance'], // NOT an initiation disposition
            );
            $this->fail('an out-of-vocabulary disposition must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['dispositions'][0])->toContain('clearance');
        }
    });

    it('rejects an unauthorized initiator (online roles lack the physical scope)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        foreach ([onlineTeamMember(), onlineSupervisor()] as $actor) {
            try {
                $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', $actor);
                $this->fail('online roles cannot initiate physical returns');
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toContain('permission to initiate returns');
            }
        }

        expect(SalesReturn::count())->toBe(0);
    });

    it('writes the RET serial into the CURRENT fiscal year (document_sequences)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);

        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));

        $activeFy = FiscalYear::active()->first();
        $seq = DB::table('document_sequences')
            ->where('doc_type', 'return')
            ->where('fiscal_year_id', $activeFy->id)
            ->first();

        expect($seq)->not()->toBeNull()
            ->and($return->return_number)->toContain($activeFy->serial_prefix);
    });
});

/*
|--------------------------------------------------------------------------
| approve / reject — the two-phase approval state machine
|--------------------------------------------------------------------------
*/

describe('approve / reject — the refund approval state machine (decision 11)', function () {
    it('supervisor approves within the limit — audited, nothing else moves', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));
        $approver = supervisor($this->b1);

        $cashRowsBefore = CashTransaction::count();

        $approved = $this->service->approveReturn($return, $approver);

        expect($approved->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($approved->approved_at)->not()->toBeNull();

        // Zero cash/stock impact: approval is paper — the ledger is exactly
        // what the fixture sale left it (its own sale_collection, 6.3).
        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(CashTransaction::count())->toBe($cashRowsBefore)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe(0);

        $log = AuditLog::where('action', 'return.approve')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('returns')
            ->and($log->user_id)->toBe($approver->id)
            ->and((float) $log->new_values['approval_limit'])->toBe(5000.0)
            ->and($log->new_values['within_limit'])->toBeTrue();
    });

    it('a supervisor attempting an ABOVE-limit approval gets the NAMED escalation error — never a silent 403', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 9000); // above the 5000 default
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));

        try {
            $this->service->approveReturn($return, supervisor($this->b1));
            $this->fail('an above-limit supervisor approval must escalate with a named error');
        } catch (ValidationException $e) {
            expect($e->errors()['approval'][0])->toContain('requires Main Branch Admin approval')
                ->and($e->errors()['approval'][0])->toContain('9,000.00');
        }

        // The return stays pending — the escalation path (BRD §11.3).
        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING);
    });

    it('the admin approves above-limit returns (return.approve.unlimited)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 9000);
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));

        $admin = User::factory()->forBranch($this->b1)->create();
        $admin->assignRole('main_branch_admin');
        $admin = $admin->fresh();

        $approved = $this->service->approveReturn($return, $admin);

        expect($approved->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($approved->approved_by)->toBe($admin->id);

        $log = AuditLog::where('action', 'return.approve')->latest('id')->first();
        expect($log->new_values['within_limit'])->toBeFalse()
            ->and((float) $log->new_values['approval_limit'])->toBe(5000.0);
    });

    it('rejects a double approve under lock — only a pending return can be approved', function () {
        [$return] = [retApprovedReturn($this->b1)[0]];

        try {
            $this->service->approveReturn($return, supervisor($this->b1));
            $this->fail('an already-approved return cannot be approved again');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('pending');
        }
    });

    it('rejects a return with a durable record — audit reason + event, zero side effects', function () {
        Event::fake([ReturnRejected::class, ReturnInitiated::class]);

        [$invoice, $garments] = retCompletedSale($this->b1);
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));
        $approver = supervisor($this->b1);

        $cashRowsBefore = CashTransaction::count();

        $rejected = $this->service->rejectReturn($return, $approver, 'Garment worn, not resellable');

        expect($rejected->refund_status)->toBe(SalesReturn::REFUND_STATUS_REJECTED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'a rejected return restores NOTHING')
            ->and(CashTransaction::count())->toBe($cashRowsBefore, 'a rejected return writes no cash row — the ledger is exactly what the sale left it');

        $log = AuditLog::where('action', 'return.reject')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('returns')
            ->and($log->reason)->toBe('Garment worn, not resellable')
            ->and($log->user_id)->toBe($approver->id);

        Event::assertDispatchedTimes(ReturnRejected::class, 1);
        Event::assertDispatched(ReturnRejected::class, fn (ReturnRejected $e) => $e->returnId === $return->id
            && $e->reason === 'Garment worn, not resellable');
    });

    it('enforces approve-side branch scope and the salesperson authority gap', function () {
        [$invoice, $garments] = retCompletedSale($this->b1);
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));

        // A B2 supervisor is out of scope.
        try {
            $this->service->approveReturn($return, supervisor($this->b2));
            $this->fail('a foreign-branch supervisor cannot approve');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('own branch');
        }

        // A salesperson holds NO approve token.
        try {
            $this->service->approveReturn($return, salesperson($this->b1));
            $this->fail('a salesperson cannot approve returns');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('approve or reject returns');
        }

        // Same surface for rejection.
        try {
            $this->service->rejectReturn($return, salesperson($this->b1), 'reason');
            $this->fail('a salesperson cannot reject returns');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('approve or reject returns');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING);
    });
});

/*
|--------------------------------------------------------------------------
| completePhysicalReturn — the atomic core
|--------------------------------------------------------------------------
*/

describe('completePhysicalReturn — WF-10 step 5 (the atomic core)', function () {
    it('completes the happy path — three-way restore, exact refund debit, completion stamps, full audit chain, event once', function () {
        Event::fake([ReturnCompleted::class, ReturnInitiated::class]);

        [$return, $garments] = retApprovedReturn($this->b1);
        $processor = salesperson($this->b1);
        $account = retBranchAccount($this->b1->id);
        $account->update(['current_balance' => 10000]); // the drawer mirror

        $completed = $this->service->completePhysicalReturn($return->fresh(), $processor, 'cash');

        // The three-way restore (sold → available at the original branch).
        retExpectThreeWay($garments[0], InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, Garment::STATUS_SOLD, Garment::STATUS_AVAILABLE, $return->id);

        // The completion stamps.
        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completed->completed_at)->not()->toBeNull()
            ->and($completed->refund_method)->toBe('cash')
            ->and($completed->refund_reference)->toBeNull();

        // THE REFUND DEBIT: one append-only row, balance_after exact.
        // The refund row by its OWN identity (Session 6.3: the fixture sale's
        // sale_collection row precedes it in the ledger).
        $cash = CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->where('reference_type', 'return')
            ->where('reference_id', $return->id)
            ->first();
        expect($cash)->not()->toBeNull()
            ->and($cash->transaction_type)->toBe(CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->and((float) $cash->amount)->toBe(-1000.0)
            ->and((float) $cash->balance_after)->toBe(9000.0)
            ->and($cash->reference_type)->toBe('return')
            ->and($cash->reference_id)->toBe($return->id)
            ->and($cash->performed_by)->toBe($processor->id)
            ->and($cash->notes)->toContain($return->return_number)
            ->and((float) $account->fresh()->current_balance)->toBe(9000.0, 'the mirror under the lock');
        // The audit chain: initiate → approve → complete, all category returns.
        $actions = AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->orderBy('id')->pluck('action')->all();
        expect($actions)->toBe(['return.initiate', 'return.approve', 'return.complete']);

        $completeLog = AuditLog::where('action', 'return.complete')->latest('id')->first();
        expect($completeLog->category)->toBe('returns')
            ->and($completeLog->user_id)->toBe($processor->id)
            ->and($completeLog->new_values['refund_status'])->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completeLog->new_values['cash_transaction_id'])->toBe($cash->id)
            ->and((float) $completeLog->new_values['balance_after'])->toBe(9000.0);

        // Events after commit, exactly once each.
        Event::assertDispatchedTimes(ReturnCompleted::class, 1);
        Event::assertDispatched(ReturnCompleted::class, fn (ReturnCompleted $e) => $e->returnId === $return->id
            && $e->itemCount === 1
            && $e->totalRefundAmount === 1000.0);
        Event::assertDispatchedTimes(ReturnInitiated::class, 1);
    });

    it('honors the refund-method rules — digital rails REQUIRE the reference, cash does not, invalid methods are named', function () {
        [$return, $garments] = retApprovedReturn($this->b1);

        // bkash WITHOUT reference → named rejection, zero side effects (the
        // cash baseline is taken after the fixture sale — its own
        // sale_collection row, Session 6.3, must stay untouched).
        $cashRowsBefore = CashTransaction::count();

        try {
            $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'bkash');
            $this->fail('bkash refunds require a reference');
        } catch (ValidationException $e) {
            expect($e->errors()['refund_reference'][0])->toContain('requires a reference');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(CashTransaction::count())->toBe($cashRowsBefore);

        // bkash WITH reference → completes; the reference is recorded (WF-10 5c).
        $completed = $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'bkash', 'BKX-TRX-000111');

        expect($completed->refund_method)->toBe('bkash')
            ->and($completed->refund_reference)->toBe('BKX-TRX-000111');
    });

    it('rejects an invalid refund method by name', function () {
        [$return] = retApprovedReturn($this->b1);

        try {
            $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'paypal');
            $this->fail('an unknown refund method must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['refund_method'][0])->toContain('Invalid refund method');
        }
    });

    it('fails the WHOLE return when a garment is somehow no longer sold (data drift) — zero partial', function () {
        [$return, $garments] = retApprovedReturn($this->b1, 2);

        // Data drift: garment 1 left `sold` by some impossible path.
        $garments[0]->update(['current_status' => Garment::STATUS_MISSING]);

        $beforeMovements = InventoryMovement::count();
        $beforeCash = CashTransaction::count();

        try {
            $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');
            $this->fail('a not-sold garment must fail the whole return');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('no longer sold')
                ->and($e->errors()['garments'][0])->toContain('nothing was restored, nothing was refunded');
        }

        // ZERO partial: no movement, no cash, no state change anywhere.
        expect(InventoryMovement::count())->toBe($beforeMovements)
            ->and(CashTransaction::count())->toBe($beforeCash)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'the healthy garment untouched')
            ->and($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('blocks completion into a CLOSED fiscal year — named rejection, zero side effects', function () {
        [$return, $garments] = retApprovedReturn($this->b1);

        FiscalYear::where('is_active', true)->update(['is_closed' => true]);

        $beforeMovements = InventoryMovement::count();
        $cashRowsBefore = CashTransaction::count();

        try {
            $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');
            $this->fail('completing into a closed fiscal period must be refused');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('fiscal year');
        }

        expect(InventoryMovement::count())->toBe($beforeMovements)
            ->and(CashTransaction::count())->toBe($cashRowsBefore, 'no cash row — the ledger is exactly what the fixture sale left it')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('rolls back WHOLE on a mid-transaction failure (missing branch account) — no restore, no cash, no audit, return still approved', function () {
        [$return, $garments] = retApprovedReturn($this->b1);
        $processor = salesperson($this->b1); // created BEFORE the counters — its audit row is not the transaction's

        // Remove the branch account — the debit fails AFTER the restores
        // were recorded in-transaction; the whole transaction must unwind.
        retBranchAccount($this->b1->id)->update(['is_active' => false]);

        $beforeMovements = InventoryMovement::count();
        $beforeAudits = AuditLog::count();

        try {
            $this->service->completePhysicalReturn($return->fresh(), $processor, 'cash');
            $this->fail('a missing branch account must fail the completion');
        } catch (ValidationException $e) {
            expect($e->errors()['cash_account'][0])->toContain('missing or inactive');
        }

        expect(InventoryMovement::count())->toBe($beforeMovements, 'the restores unwound')
            ->and(AuditLog::count())->toBe($beforeAudits, 'no audit rows survived')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('rejects a duplicate completion — the state guard names the completed status', function () {
        [$return, $garments] = retApprovedReturn($this->b1);
        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        $movementsAfterFirst = InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count();
        $cashAfterFirst = CashTransaction::count();

        try {
            $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');
            $this->fail('a completed return cannot complete twice');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('already completed');
        }

        // No second debit, no second restore — the money-integrity core.
        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe($movementsAfterFirst)
            ->and(CashTransaction::count())->toBe($cashAfterFirst);
    });

    it('enforces completion branch scope and the online-role authority gap at the service level', function () {
        [$return] = retApprovedReturn($this->b1);

        try {
            $this->service->completePhysicalReturn($return, salesperson($this->b2), 'cash');
            $this->fail('a foreign-branch processor cannot complete');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('own branch');
        }

        try {
            $this->service->completePhysicalReturn($return, onlineTeamMember(), 'cash');
            $this->fail('online roles cannot process physical refunds');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('permission to process return refunds');
        }
    });

    it('THE CASH HAND-OFF GUARD: the return path writes ONLY refund_disbursement cash rows (query-level, the 4.8 boundary pattern)', function () {
        [$return] = retApprovedReturn($this->b1);

        // Session 6.3 (docs/23 §3.7 decision 1, ADR-027): the fixture's cash
        // POS sale now legitimately posts its own `sale_collection` row, so
        // the query-level guard reads the type set the RETURN PATH
        // INTRODUCES (before/after the completion) — the ADR-025 boundary
        // assertion, stated against today's ledger.
        $typesBefore = DB::table('cash_transactions')->distinct()->pluck('transaction_type')->all();

        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'nagad', 'NG-REF-1');

        $typesAfter = DB::table('cash_transactions')->distinct()->pluck('transaction_type')->all();
        $introduced = array_values(array_diff($typesAfter, $typesBefore));

        expect($typesBefore)->toBe([CashTransaction::TYPE_SALE_COLLECTION], 'the only cash row before the completion is the fixture sale\'s own collection')
            ->and($introduced)->toBe([CashTransaction::TYPE_REFUND_DISBURSEMENT], 'the return path INTRODUCES ONLY refund_disbursement rows — never a second type')
            ->and(DB::table('cash_transactions')->where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)->count())->toBe(1)
            // And the 5.4 migration's hand-off: the branch account exists and took the debit.
            ->and(retBranchAccount($this->b1->id)->current_balance)->toBe('-1000.00');
    });

    it('a zero-amount refund completes with NO cash row (the amount <> 0 CHECK records only money that moved)', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 500);
        $cashRowsBefore = CashTransaction::count();
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));
        $this->service->approveReturn($return, supervisor($this->b1));

        // Simulate the fully-discounted line: the immutable item's refund
        // is 0.00 (the exchange-same-price shape, crux A) — server-side
        // total recomputed at initiation would be 0 only if the ITEM price
        // is 0; adjust the item to simulate a 0-price sale line.
        DB::table('return_items')->where('return_id', $return->id)->update(['refund_amount' => 0]);
        DB::table('returns')->where('id', $return->id)->update(['total_refund_amount' => 0]);

        $completed = $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and(CashTransaction::count())->toBe($cashRowsBefore, 'no money moved — NO refund row (the ledger is exactly what the fixture sale left it: its own collection)')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the restore still happened');
    });
});

/*
|--------------------------------------------------------------------------
| The defective path — the WF-10 → WF-12 junction (decision 2)
|--------------------------------------------------------------------------
*/

describe('the defective path — two governed movements, the auto-linked damage report', function () {
    it('a defective-marked return restores THEN re-blocks: full movement trail, auto report, audit linkage, events after commit', function () {
        Event::fake([ReturnCompleted::class, DamageReported::class]);

        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);
        $return = $this->service->initiatePhysicalReturn(
            $invoice,
            $garments->pluck('id')->all(),
            'Zip broken two days in',
            salesperson($this->b1),
            [$garments[0]->id => ReturnItem::DISPOSITION_DAMAGED],
        );

        expect($return->is_defective)->toBeTrue()
            ->and($return->items->first()->disposition)->toBe(ReturnItem::DISPOSITION_DAMAGED);

        $this->service->approveReturn($return, supervisor($this->b1));
        $completed = $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        // The item carries the damaged disposition; the return is flagged.
        expect($completed->is_defective)->toBeTrue();

        // TWO governed movements in one ledger trail:
        $restore = InventoryMovement::where('garment_id', $garments[0]->id)
            ->where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->latest('id')->first();
        $damage = InventoryMovement::where('garment_id', $garments[0]->id)
            ->where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->latest('id')->first();

        expect($restore)->not()->toBeNull()
            ->and($restore->from_status)->toBe(Garment::STATUS_SOLD)
            ->and($restore->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($restore->reference_type)->toBe('return')
            ->and($damage)->not()->toBeNull()
            ->and($damage->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($damage->to_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($damage->reference_type)->toBe('damage_report');

        // The garment ends DAMAGED (NOT restocked) — the block re-asserted.
        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garments[0]->fresh()->canBeSold())->toBeFalse()
            ->and(GarmentCurrentStock::find($garments[0]->id)->current_status)->toBe(Garment::STATUS_DAMAGED);

        // The AUTO-CREATED report: DMG number, the return carried in the
        // description, the reporting branch = the ORIGINAL branch.
        $report = DamageReport::where('garment_id', $garments[0]->id)->firstOrFail();
        expect($report->report_number)->toMatch('/^DMG-\d{2}-\d{5}$/')
            ->and($report->branch_id)->toBe($this->b1->id)
            ->and($report->damage_description)->toContain($completed->return_number)
            ->and($report->damage_description)->toContain('Zip broken two days in')
            ->and($report->status)->toBe(DamageReport::STATUS_PENDING);

        // The damage.report audit carries the RETURN LINKAGE (queryable).
        $dmgLog = AuditLog::where('action', 'damage.report')->where('reference_id', $report->id)->first();
        expect($dmgLog)->not()->toBeNull()
            ->and($dmgLog->category)->toBe('damaged_stock')
            ->and($dmgLog->new_values['auto_created_by_return_id'])->toBe($completed->id)
            ->and($dmgLog->new_values['auto_created_by_return_number'])->toBe($completed->return_number);

        // Events after commit — the junction fires BOTH module events.
        Event::assertDispatchedTimes(DamageReported::class, 1);
        Event::assertDispatched(DamageReported::class, fn (DamageReported $e) => $e->reportId === $report->id);
        Event::assertDispatchedTimes(ReturnCompleted::class, 1);
    });

    it('handles MIXED dispositions in one return atomically — restock items available, defective item damaged', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 3, 1000);

        $return = $this->service->initiatePhysicalReturn(
            $invoice,
            $garments->pluck('id')->all(),
            'One defective, two fine',
            salesperson($this->b1),
            [
                $garments[0]->id => ReturnItem::DISPOSITION_RESTOCK,
                $garments[1]->id => ReturnItem::DISPOSITION_DAMAGED,
                $garments[2]->id => ReturnItem::DISPOSITION_RESTOCK,
            ],
        );

        $this->service->approveReturn($return, supervisor($this->b1));
        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garments[2]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(DamageReport::count())->toBe(1, 'exactly one auto report for the one defective item');
    });

    it('the composed report is a FIRST-CLASS damage report — the 5.3 machinery verifies, inspects, and dispositions it', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 1000);
        $return = $this->service->initiatePhysicalReturn(
            $invoice,
            [$garments[0]->id],
            'Defective zipper',
            salesperson($this->b1),
            [$garments[0]->id => ReturnItem::DISPOSITION_DAMAGED],
        );
        $this->service->approveReturn($return, supervisor($this->b1));
        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        $report = DamageReport::where('garment_id', $garments[0]->id)->firstOrFail();
        $damageService = app(DamageService::class);

        // The FULL 5.2/5.3 chain runs on the composed report unchanged:
        // verify → route → inspect → repair → sellable again at Main.
        $damageService->verifyDamage($report->fresh(), supervisor($this->b1), 'Physically confirmed');
        $damageService->routeToMain($report->fresh(), supervisor($this->b1));
        $damageService->startInspection($report->fresh(), adminUser());
        $damageService->decideDisposition($report->fresh(), adminUser(), DamageReport::DISPOSITION_REPAIR, 'Tailored');

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->main->id)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_REPAIR);
    });
});

/*
|--------------------------------------------------------------------------
| Partial returns across visits (decision 13)
|--------------------------------------------------------------------------
*/

describe('partial returns — any subset, across visits', function () {
    it('returns one of three items today and another next week — both succeed, totals per return exact', function () {
        [$invoice, $garments] = retCompletedSale($this->b1, null, 3, 1000);
        $cashRowsBefore = CashTransaction::count();
        $initiator = salesperson($this->b1);

        // Visit 1: one item.
        $return1 = $this->service->initiatePhysicalReturn($invoice, [$garments[0]->id], 'Visit 1', $initiator);
        $this->service->approveReturn($return1, supervisor($this->b1));
        $this->service->completePhysicalReturn($return1->fresh(), $initiator, 'cash');

        // The invoice remains completed and untouched.
        expect($invoice->fresh()->status)->toBe(SaleInvoice::STATUS_COMPLETED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        // Visit 2 (next week): another item of the SAME invoice.
        $invoice2 = $invoice->fresh();
        $invoice2->completed_at = now()->subDays(7)->addHours(2); // still inside the window
        $invoice2->save();

        $return2 = $this->service->initiatePhysicalReturn($invoice2, [$garments[1]->id], 'Visit 2', $initiator);
        $this->service->approveReturn($return2, supervisor($this->b1));
        $this->service->completePhysicalReturn($return2->fresh(), $initiator, 'cash');

        expect((float) $return1->total_refund_amount)->toBe(1000.0)
            ->and((float) $return2->total_refund_amount)->toBe(1000.0)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            // Ledger + cash consistent across the two visits.
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe(2)
            // The fixture sale's own sale_collection (Session 6.3) + exactly
            // the two visit debits.
            ->and(CashTransaction::count())->toBe($cashRowsBefore + 2)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)->count())->toBe(2)
            ->and((float) retBranchAccount($this->b1->id)->current_balance)->toBe(-2000.0);
    });
});

/*
|--------------------------------------------------------------------------
| Exchange linkage (docs/20 §4.1 crux A)
|--------------------------------------------------------------------------
*/

describe('exchange linkage — the return + the linked new sale', function () {
    it('links a completed same-branch replacement sale AFTER the return; re-link rejected', function () {
        [$return] = retApprovedReturn($this->b1);
        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        // The replacement: a NEW ordinary POS sale at the same branch,
        // created after the return completed. The timestamp columns are
        // second-precision, so a same-second completion+sale would tie —
        // pin the return a minute back to make "after" unambiguous.
        $return->update(['completed_at' => now()->subMinute()]);
        $return = $return->fresh();

        // The replacement: a NEW ordinary POS sale at the same branch.
        [$replacement] = retCompletedSale($this->b1, null, 1, 1200);

        $linked = $this->service->linkExchangeSale($return->fresh(), $replacement, salesperson($this->b1));

        expect($linked->replacement_sale_invoice_id)->toBe($replacement->id);

        // The price difference is NOT stored — only the link.
        expect($linked->total_refund_amount)->toBe($return->total_refund_amount);

        $log = AuditLog::where('action', 'return.exchange_link')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('returns')
            ->and($log->new_values['replacement_invoice_number'])->toBe($replacement->invoice_number);

        // Idempotency: re-link rejected (even to the same invoice).
        try {
            $this->service->linkExchangeSale($return->fresh(), $replacement, salesperson($this->b1));
            $this->fail('a re-link must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['replacement'][0])->toContain('already linked');
        }
    });

    it('rejects a replacement sale at another branch, one before the return, and a non-completed invoice — all named', function () {
        [$return] = retApprovedReturn($this->b1);
        $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');
        $return = $return->fresh();

        [$otherBranchSale] = retCompletedSale($this->b2);
        try {
            $this->service->linkExchangeSale($return, $otherBranchSale, salesperson($this->b1));
            $this->fail('a cross-branch replacement must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['replacement'][0])->toContain('same branch');
        }

        // A sale completed BEFORE the return: fake an older completion.
        [$olderSale] = retCompletedSale($this->b1);
        $olderSale->update(['completed_at' => now()->subDays(5)]);
        try {
            $this->service->linkExchangeSale($return, $olderSale, salesperson($this->b1));
            $this->fail('a pre-return replacement must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['replacement'][0])->toContain('AFTER the return');
        }

        // A draft replacement.
        $seller = salesperson($this->b1);
        auth()->login($seller);
        $draft = SaleInvoice::create([
            'invoice_number' => 'INV-99-88888',
            'branch_id' => $this->b1->id,
            'salesperson_id' => $seller->id,
            'fiscal_year_id' => FiscalYear::active()->first()->id,
            'sale_type' => 'retail',
            'subtotal' => 0, 'total_discount' => 0, 'total_amount' => 0, 'total_paid' => 0,
            'status' => SaleInvoice::STATUS_DRAFT,
        ]);
        try {
            $this->service->linkExchangeSale($return, $draft, salesperson($this->b1));
            $this->fail('a draft replacement must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['replacement'][0])->toContain('completed POS sale');
        }
    });

    it('an unlinked return stands alone — the column stays null when no replacement was sold', function () {
        [$return] = retApprovedReturn($this->b1);
        $completed = $this->service->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        expect($completed->replacement_sale_invoice_id)->toBeNull()
            ->and($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED);
    });
});

/*
|--------------------------------------------------------------------------
| ReturnLimitService — the approval-limit surface (decision 7)
|--------------------------------------------------------------------------
*/

describe('ReturnLimitService — system_settings override, config fallback', function () {
    it('falls back to the config default (5000) when no override exists', function () {
        expect(app(ReturnLimitService::class)->limit())->toBe(5000.0);
    });

    it('reads the system_settings override when present', function () {
        SystemSetting::setValue(ReturnLimitService::SETTING_KEY, '2500');

        expect(app(ReturnLimitService::class)->limit())->toBe(2500.0);
    });

    it('falls back to config on a CORRUPTED (non-numeric) override — never a hard failure', function () {
        SystemSetting::setValue(ReturnLimitService::SETTING_KEY, 'not-a-number');

        expect(app(ReturnLimitService::class)->limit())->toBe(5000.0);
    });

    it('writes the override admin-only, validates negatives, and audits via the settings surface', function () {
        $service = app(ReturnLimitService::class);

        // Non-admin rejected.
        try {
            $service->setLimit(2500, salesperson($this->b1));
            $this->fail('only settings authority can write the limit');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('settings authority');
        }

        // Negative rejected.
        try {
            $service->setLimit(-5, adminUser());
            $this->fail('a negative limit must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['refund_approval_limit'][0])->toContain('non-negative');
        }

        // Admin write lands + is audited by the SystemSetting trait (the
        // FIRST write is create; the later clear is update).
        $service->setLimit(2500, adminUser());

        expect(SystemSetting::getValue(ReturnLimitService::SETTING_KEY))->toBe('2500')
            ->and($service->limit())->toBe(2500.0)
            ->and(AuditLog::where('action', 'system_setting.create')->where('reference_type', 'system_setting')->exists())->toBeTrue();

        // The limit is live in the approval machine: a 3000 refund now
        // escalates for the supervisor.
        [$invoice, $garments] = retCompletedSale($this->b1, null, 1, 3000);
        $return = $this->service->initiatePhysicalReturn($invoice, $garments->pluck('id')->all(), 'reason', salesperson($this->b1));

        try {
            $this->service->approveReturn($return, supervisor($this->b1));
            $this->fail('3000 now exceeds the 2500 override');
        } catch (ValidationException $e) {
            expect($e->errors()['approval'][0])->toContain('requires Main Branch Admin approval');
        }

        // Null clears the override — the config default applies again.
        $service->setLimit(null, adminUser());
        expect(SystemSetting::getValue(ReturnLimitService::SETTING_KEY))->toBeNull()
            ->and($service->limit())->toBe(5000.0);
    });
});

/*
|--------------------------------------------------------------------------
| The branch cash-account surface (deliverable 2)
|--------------------------------------------------------------------------
*/

describe('the branch cash-account surface — the 5.4 widening + seeding', function () {
    it('seeds ONE branch account per active physical branch — Main included, online channel excluded', function () {
        $accounts = CashAccount::where('account_type', 'branch')->get();

        expect($accounts->pluck('branch_id')->sort()->values()->toArray())
            ->toBe([$this->main->id, $this->b1->id, $this->b2->id, $this->b3->id])
            ->and($accounts->where('branch_id', $this->onlineBranch->id)->isEmpty())->toBeTrue();

        // The online-channel account from Phase 4 still exists.
        expect(CashAccount::where('account_type', 'online_channel')->where('branch_id', $this->onlineBranch->id)->exists())->toBeTrue();
    });

    it('seeding is IDEMPOTENT (re-running BranchSeeder creates no duplicates)', function () {
        $this->seed(BranchSeeder::class);

        expect(CashAccount::where('account_type', 'branch')->count())->toBe(4);
    });

    it('the UNIQUE(account_type, branch_id) backstop rejects a duplicate branch account (23505)', function () {
        try {
            DB::statement(
                'insert into cash_accounts (account_type, branch_id, current_balance, is_active, created_at, updated_at) '
                ."values ('branch', {$this->b1->id}, 0, true, now(), now())"
            );
            $this->fail('the UNIQUE backstop must reject a duplicate branch account');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23505');
        }
    });
});
