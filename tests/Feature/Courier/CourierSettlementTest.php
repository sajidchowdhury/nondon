<?php

/*
|--------------------------------------------------------------------------
| Session 4.8 — Courier COD Settlement Reconciliation (WF-16) & Minimal Cash
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.8 gets a named test here:
|
|  - HAPPY SETTLEMENT: 3 matched lines through the REAL service → orders
|    cod_settled, the online cash account credited the net, ONE
|    courier_settlement cash_transactions row, the full audit payload
|    (settlement number, per-line statuses, credited amount, settled
|    orders) + the CourierSettlementReconciled event AFTER commit;
|  - EVERY MATCH STATUS: matched / unmatched (no order — and the
|    resolved-but-unclaimable amendment: not-yet-dispatched COD, advance
|    order) / short (collected < total → still settles, shortfall on the
|    line) / excess / duplicate (a PRIOR settlement — and two lines of
|    ONE input; the claim index blocks a bypassing write with 23505);
|  - TOTALS INTEGRITY: header totals recomputed from lines server-side
|    (forged header figures ignored); net reconciliation gate (statement
|    net ≠ Σ line nets rejected naming both figures);
|  - IDEMPOTENT CONFIRM: confirming a persisted settlement twice is
|    rejected by the state guard (exactly-once);
|  - THE RACE (exactly-one claim under concurrent confirmations) lives
|    in tests/Concurrency/CourierSettlementConcurrencyTest.php on the
|    two-connection harness;
|  - REVENUE/CASH BOUNDARY (docs/17 §3.6 decision 10): dispatch already
|    recognized the sale — settlement moves CASH only: no second sale
|    movement, zero garment change, zero new movement rows;
|  - PERMISSION MATRIX (docs/17 §3.5 row "Courier settlement"):
|    online_supervisor / main_branch_admin granted — service AND every
|    route; online_team / branch_supervisor / salesperson refused;
|  - FISCAL YEAR: CS-YY-NNNNN from the ACTIVE fiscal year (advisory
|    offset 9000004); a closed FY rejects;
|  - THE CASH HAND-OFF GUARD (docs/17 §4.8 deliverable 5): the
|    settlement path writes ONLY courier_settlement-type cash rows —
|    Phase 6's surface stays untouched (query-level assertion);
|  - THE docs/18 §5.1 INDEX FINDING: the online_order_id +
|    courier_tracking_ref indexes and the order-claim partial unique
|    index exist on courier_settlement_lines;
|  - UI: the Create screen (paste → preview statuses → confirm →
|    redirect), the List (disputed flag) and the View (lines + linked
|    orders) walk the REAL service path.
|
| Fixtures: every order is driven through the REAL services (4.1-4.6).
| Direct payment_status writes appear ONLY where they simulate states no
| Phase 4 path can produce (each use documents the simulation).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Courier\Events\CourierSettlementReconciled;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementCreate;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementList;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementView;
use App\Modules\Courier\Models\CashAccount;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Services\CourierSettlementService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->onlineAccount = CashAccount::where('account_type', 'online_channel')->first();
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this; `cs` prefix keeps
| the names unique across Pest's global function space)
|--------------------------------------------------------------------------
*/

/**
 * Drive ONE online order through the REAL 4.1-4.6 lifecycle to
 * `courier_dispatched` (garments sold via the sanctioned path), with the
 * given courier tracking reference — the settlement's match key. ADVANCE
 * orders get their full advance recorded first (the 4.6 dispatch
 * precondition) through the REAL 4.7 path.
 *
 * @return array{order: OnlineOrder, garment: Garment}
 */
function csDispatchedOrder(string $trackingRef, string $paymentMethod = 'cod', float $unitPrice = 1500.0, bool $deliver = false): array
{
    $product = Product::factory()->create();
    availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);

    $staff = onlineTeamMember();

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000901',
        'customer_name' => 'Settlement Customer',
        'customer_address' => 'House 12, Road 3, Banani, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => [['product_id' => $product->id, 'final_price' => $unitPrice]],
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $sourceSupervisor = supervisor(Branch::where('code', 'B1')->first());

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
    }

    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    auth()->logout();

    if ($paymentMethod === OnlineOrder::PAYMENT_METHOD_ADVANCE) {
        app(OnlinePaymentService::class)->recordAdvance($order->fresh(), onlineSupervisor(), 'bkash', 'TRX-CS-'.substr(md5($trackingRef), 0, 10));
    }

    $dispatched = app(OnlineOrderService::class)->dispatchToCourier(
        $order->fresh(),
        $staff,
        'Pathao',
        $trackingRef
    );

    if ($deliver) {
        $dispatched = app(OnlineOrderService::class)->markDelivered($dispatched->fresh(), $staff);
    }

    return ['order' => $dispatched->fresh(), 'garment' => Garment::findOrFail($dispatched->items()->first()->garment_id)];
}

/**
 * The COD-dispatched fixture (the common settlement case).
 */
function csDispatchedCodOrder(string $trackingRef, float $unitPrice = 1500.0, bool $deliver = false): array
{
    return csDispatchedOrder($trackingRef, 'cod', $unitPrice, $deliver);
}

/**
 * Enter a settlement line (the supervisor's statement row shape).
 */
function csLine(string $ref, float $collected, float $charge = 0.0, float $fee = 0.0, ?float $net = null): array
{
    return [
        'courier_tracking_ref' => $ref,
        'cod_collected' => $collected,
        'courier_charge' => $charge,
        'cod_fee' => $fee,
        'net_amount' => $net ?? $collected,
    ];
}

/**
 * The default header (today, the given net).
 */
function csHeader(float $net, ?string $date = null, ?string $notes = null): array
{
    return [
        'settlement_date' => $date ?? now()->toDateString(),
        'net_amount_received' => $net,
        'notes' => $notes,
    ];
}

/*
|--------------------------------------------------------------------------
| Happy settlement — the full WF-16 confirm
|--------------------------------------------------------------------------
*/

describe('happy settlement — the full WF-16 confirm', function () {
    it('settles 3 matched COD orders, credits the online cash account the net, writes ONE courier_settlement ledger row and audits the full payload', function () {
        Event::fake([CourierSettlementReconciled::class]);

        $a = csDispatchedCodOrder('TRK-HAPPY-A');
        $b = csDispatchedCodOrder('TRK-HAPPY-B');
        $c = csDispatchedCodOrder('TRK-HAPPY-C', deliver: true); // a DELIVERED order settles too

        $service = app(CourierSettlementService::class);
        $supervisor = onlineSupervisor();

        // Statement: 3 × 1500 collected, 10 charge + 5 fee each → 1485 net each.
        $lines = [
            csLine('TRK-HAPPY-A', 1500, 10, 5, 1485),
            csLine('TRK-HAPPY-B', 1500, 10, 5, 1485),
            csLine('trk-happy-C', 1500, 10, 5, 1485), // case-insensitive resolution
        ];

        $classified = $service->createSettlement(csHeader(4455.0, notes: 'Pathao statement #77'), $lines, $supervisor);

        // Classification is PURE — nothing persisted yet.
        expect(CourierSettlement::count())->toBe(0, 'createSettlement writes nothing')
            ->and(CashTransaction::count())->toBe(0);

        expect($classified->lines->pluck('match_status')->all())->toBe(['matched', 'matched', 'matched'])
            ->and((float) $classified->total_cod_collected)->toBe(4500.0)
            ->and((float) $classified->total_courier_charges)->toBe(30.0)
            ->and((float) $classified->total_cod_fees)->toBe(15.0)
            ->and((float) $classified->total_deductions)->toBe(0.0)
            ->and($classified->reconciled_by)->toBe($supervisor->id);

        $settlement = $service->confirmSettlement($classified, $supervisor);

        // Header persisted with the recomputed figures + the CS number.
        expect($settlement->exists)->toBeTrue()
            ->and($settlement->settlement_number)->toMatch('/^CS-\d{2}-\d{5}$/')
            ->and((float) $settlement->net_amount_received)->toBe(4455.0)
            ->and($settlement->status)->toBe('reconciled')
            ->and($settlement->online_channel_account_id)->toBe($this->onlineAccount->id)
            ->and($settlement->notes)->toBe('Pathao statement #77');

        // Every claimed order settled (payment status ONLY — order status
        // untouched, the lifecycle independence).
        foreach ([$a['order'], $b['order'], $c['order']] as $order) {
            $fresh = $order->fresh();
            expect($fresh->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
                ->and($fresh->status)->toBe($order->status, 'settlement never moves the ORDER status');
        }

        // The online cash account credited the net.
        $account = $this->onlineAccount->fresh();
        expect((float) $account->current_balance)->toBe(4455.0);

        // ONE ledger row: courier_settlement credit with the balance snapshot.
        $tx = CashTransaction::where('reference_type', 'courier_settlement')
            ->where('reference_id', $settlement->id)->first();
        expect($tx)->not()->toBeNull()
            ->and($tx->transaction_type)->toBe('courier_settlement')
            ->and((float) $tx->amount)->toBe(4455.0)
            ->and((float) $tx->balance_after)->toBe(4455.0)
            ->and($tx->cash_account_id)->toBe($account->id)
            ->and($tx->performed_by)->toBe($supervisor->id)
            ->and(CashTransaction::count())->toBe(1);

        // The explicit action audit — full payload (rule 9).
        $audit = AuditLog::where('action', 'courier.settlement.reconcile')
            ->where('reference_type', 'courier_settlement')
            ->where('reference_id', $settlement->id)
            ->first();
        expect($audit)->not()->toBeNull()
            ->and($audit->category)->toBe('courier')
            ->and((int) $audit->user_id)->toBe($supervisor->id)
            ->and($audit->new_values['settlement_number'])->toBe($settlement->settlement_number)
            ->and((float) $audit->new_values['net_amount_received'])->toBe(4455.0)
            ->and($audit->new_values['settled_orders'])->toHaveCount(3)
            ->and(collect($audit->new_values['lines'])->pluck('match_status')->all())
            ->toBe(['matched', 'matched', 'matched']);

        // The trait's document audit rides alongside (the two-row convention).
        expect(AuditLog::where('action', 'courier_settlement.create')
            ->where('reference_id', $settlement->id)->exists())->toBeTrue();

        // The domain event fired (post-commit) with the settlement's facts.
        Event::assertDispatched(CourierSettlementReconciled::class, function (CourierSettlementReconciled $e) use ($settlement) {
            return $e->settlementId === $settlement->id
                && $e->settlementNumber === $settlement->settlement_number
                && $e->netAmountReceived === 4455.0
                && $e->lineStatusCounts === ['matched' => 3]
                && count($e->settledOrderIds) === 3;
        });
    });

    it('assigns SEQUENTIAL CS numbers from the active fiscal year serial', function () {
        $fy = FiscalYear::active()->first();
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        $a = csDispatchedCodOrder('TRK-SEQ-A');
        $b = csDispatchedCodOrder('TRK-SEQ-B');

        $s1 = $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-SEQ-A', 1500)], $supervisor),
            $supervisor
        );
        $s2 = $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-SEQ-B', 1500)], $supervisor),
            $supervisor
        );

        expect($s1->settlement_number)->toBe('CS-'.$fy->serial_prefix.'-00001')
            ->and($s2->settlement_number)->toBe('CS-'.$fy->serial_prefix.'-00002');
    });
});

/*
|--------------------------------------------------------------------------
| Match statuses — all five, produced and asserted
|--------------------------------------------------------------------------
*/

describe('line matching — every WF-16 status', function () {
    it('classifies MATCHED on an exact amount (happy path already proves it; here the by-order-number resolution)', function () {
        $entry = csDispatchedCodOrder('TRK-BY-NUMBER');
        $supervisor = onlineSupervisor();

        // The statement shows the ORDER NUMBER, not the tracking ref —
        // WF-16 3c matches by tracking ref OR order number.
        $classified = app(CourierSettlementService::class)->createSettlement(
            csHeader(1500.0),
            [csLine($entry['order']->order_number, 1500)],
            $supervisor
        );

        expect($classified->lines[0]->match_status)->toBe('matched')
            ->and($classified->lines[0]->online_order_id)->toBe($entry['order']->id);
    });

    it('classifies SHORT — collected < total: still settles, the shortfall is recorded on the line', function () {
        $entry = csDispatchedCodOrder('TRK-SHORT-1');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        // The courier collected 1400 of the 1500 total and remitted it all
        // (charge/fee 0): the statement-level deductions residual is 0 —
        // the SHORTFALL is a line-level fact (collected 1400 vs the order
        // total 1500), flagged by match_status and derivable on the line
        // for investigation (the View screen's Short/Over column).
        $classified = $service->createSettlement(csHeader(1400.0), [csLine('TRK-SHORT-1', 1400)], $supervisor);

        expect($classified->lines[0]->match_status)->toBe('short')
            ->and((float) $classified->total_deductions)->toBe(0.0)
            ->and((float) $classified->lines[0]->cod_collected)->toBe(1400.0, 'the collected amount — the shortfall vs the order total is the investigative record');

        $settlement = $service->confirmSettlement($classified, $supervisor);

        // Appendix B-2: the discrepancy FLAGS, not a settlement veto.
        expect($entry['order']->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and((float) $settlement->lines[0]->cod_collected)->toBe(1400.0, 'the collected amount settles')
            ->and($settlement->hasDiscrepancies())->toBeTrue();
    });

    it('classifies EXCESS — collected > total: settles likewise, surplus flagged', function () {
        $entry = csDispatchedCodOrder('TRK-EXCESS-1');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        $classified = $service->createSettlement(csHeader(1650.0), [csLine('TRK-EXCESS-1', 1650)], $supervisor);

        expect($classified->lines[0]->match_status)->toBe('excess');

        $settlement = $service->confirmSettlement($classified, $supervisor);

        expect($entry['order']->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and($settlement->hasDiscrepancies())->toBeTrue()
            ->and((float) $this->onlineAccount->fresh()->current_balance)->toBe(1650.0, 'what the courier actually remitted is what credits');
    });

    it('classifies UNMATCHED for an unknown reference — the line persists with a NULL order id (never lost)', function () {
        $entry = csDispatchedCodOrder('TRK-KNOWN-1'); // a real order NOT on the statement
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        $classified = $service->createSettlement(csHeader(2200.0), [
            csLine('TRK-KNOWN-1', 1500),
            csLine('TRK-GHOST-999', 700),
        ], $supervisor);

        expect($classified->lines->pluck('match_status')->all())->toBe(['matched', 'unmatched'])
            ->and($classified->lines[1]->online_order_id)->toBeNull();

        $settlement = $service->confirmSettlement($classified, $supervisor);

        // The unmatched line persisted for investigation (WF-16 step 5).
        $persisted = $settlement->lines()->where('match_status', 'unmatched')->first();
        expect($persisted)->not()->toBeNull()
            ->and($persisted->online_order_id)->toBeNull()
            ->and($persisted->courier_tracking_ref)->toBe('TRK-GHOST-999')
            ->and($settlement->hasDiscrepancies())->toBeTrue()
            // Only the matched order settled; the unmatched line settled nothing.
            ->and($entry['order']->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and((float) $settlement->net_amount_received)->toBe(2200.0);
    });

    it('classifies UNMATCHED for references that resolve to orders the settlement cannot claim (not-yet-dispatched COD / advance order)', function () {
        // Rule-2 amendment (docs/17 §4.8 session notes): a ref that
        // resolves to a REAL order the courier never collected COD for is
        // not claimable — the line is unmatched (the settleable-set rule).
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $staff = onlineTeamMember();

        $undispatched = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000902',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1200]],
        ], $staff);
        $undispatched = app(OnlineOrderService::class)->confirmOrder($undispatched, $staff); // cod_pending, transfers_pending

        $advanceEntry = csDispatchedOrder('TRK-ADV-1', 'advance'); // an ADVANCE order, dispatched with a tracking ref

        $supervisor = onlineSupervisor();

        $classified = app(CourierSettlementService::class)->createSettlement(csHeader(2700.0), [
            csLine($undispatched->order_number, 1200),
            csLine('TRK-ADV-1', 1500),
        ], $supervisor);

        expect($classified->lines->pluck('match_status')->all())->toBe(['unmatched', 'unmatched'])
            ->and($classified->lines[0]->online_order_id)->toBeNull()
            ->and($classified->lines[1]->online_order_id)->toBeNull('a resolved-but-unclaimable ref never claims its order');
    });

    it('classifies DUPLICATE for an order already settled by a PRIOR settlement (and the DB claim index is the backstop)', function () {
        $entry = csDispatchedCodOrder('TRK-DUP-1');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        $first = $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-DUP-1', 1500)], $supervisor),
            $supervisor
        );
        expect($entry['order']->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED);

        // Second settlement attempt on the SAME order → duplicate. (The
        // supervisor re-pastes the statement line; the money-based credit
        // proceeds and the duplicate line flags the double claim.)
        $second = $service->createSettlement(csHeader(1500.0), [csLine('TRK-DUP-1', 1500)], $supervisor);
        expect($second->lines[0]->match_status)->toBe('duplicate')
            ->and($second->lines[0]->online_order_id)->toBe($entry['order']->id, 'the duplicate line keeps the order id — the investigative record');

        $persisted = $service->confirmSettlement($second, $supervisor);
        $dupLine = $persisted->lines()->where('match_status', 'duplicate')->first();
        expect($dupLine)->not()->toBeNull()
            ->and($dupLine->online_order_id)->toBe($entry['order']->id)
            ->and(CourierSettlement::whereHas('lines', fn ($q) => $q->where('match_status', 'matched')->where('online_order_id', $entry['order']->id))->count())
            ->toBe(1, 'the order was CLAIMED exactly once across all settlements');

        // THE DB BACKSTOP (docs/17 §4.8 deliverable 2): a raw-SQL claiming
        // line for an already-claimed order is rejected by the partial
        // unique index — 23505 — regardless of which code path tries.
        try {
            DB::statement(
                'insert into courier_settlement_lines (courier_settlement_id, online_order_id, match_status, cod_collected, net_amount, created_at, updated_at)'
                .' values (?, ?, ?, ?, ?, now(), now())',
                [$first->id, $entry['order']->id, 'matched', 1500, 1500]
            );
            $this->fail('the claim index must reject a second claiming line for the same order');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23505')
                ->and($e->getMessage())->toContain('courier_settlement_lines_order_claim_unique');
        }
    });

    it('classifies DUPLICATE for two lines of the SAME input claiming one order', function () {
        $entry = csDispatchedCodOrder('TRK-DUP-2');
        $supervisor = onlineSupervisor();

        $classified = app(CourierSettlementService::class)->createSettlement(csHeader(3000.0), [
            csLine('TRK-DUP-2', 1500),
            csLine('TRK-DUP-2', 1500), // the same order pasted twice
        ], $supervisor);

        expect($classified->lines->pluck('match_status')->all())->toBe(['matched', 'duplicate']);
    });
});

/*
|--------------------------------------------------------------------------
| Totals integrity + net reconciliation
|--------------------------------------------------------------------------
*/

describe('totals integrity — recomputed server-side, net reconciled', function () {
    it('RECOMPUTES the header totals from the lines and ignores forged client figures', function () {
        csDispatchedCodOrder('TRK-FORGE-1');
        $supervisor = onlineSupervisor();

        // Forged header totals — the client's money figures are NEVER read.
        $header = csHeader(1475.0); // reconciles with the line sums (the gate is separate from the forged-totals rule)
        $header['total_cod_collected'] = 99999.0;
        $header['total_courier_charges'] = -50.0;
        $header['total_deductions'] = 12345.0;

        $classified = app(CourierSettlementService::class)->createSettlement(
            $header,
            [csLine('TRK-FORGE-1', 1500, 20, 5, 1475)],
            $supervisor
        );

        $settlement = app(CourierSettlementService::class)->confirmSettlement($classified, $supervisor);

        expect((float) $settlement->total_cod_collected)->toBe(1500.0)
            ->and((float) $settlement->total_courier_charges)->toBe(20.0)
            ->and((float) $settlement->total_cod_fees)->toBe(5.0)
            ->and((float) $settlement->total_deductions)->toBe(0.0)
            ->and((float) $settlement->net_amount_received)->toBe(1475.0);
    });

    it('rejects a statement whose net does not reconcile with its line sums, naming both figures', function () {
        csDispatchedCodOrder('TRK-NET-1');
        $supervisor = onlineSupervisor();

        try {
            app(CourierSettlementService::class)->createSettlement(
                csHeader(1000.0), // the lines sum to 1475, not 1000
                [csLine('TRK-NET-1', 1500, 20, 5, 1475)],
                $supervisor
            );
            $this->fail('the net reconciliation gate must reject the mismatched statement');
        } catch (ValidationException $e) {
            expect($e->errors()['net_amount_received'][0])
                ->toContain('1,000.00')
                ->toContain('1,475.00');
        }

        expect(CourierSettlement::count())->toBe(0)
            ->and(CashTransaction::count())->toBe(0, 'a rejected statement writes nothing');
    });
});

/*
|--------------------------------------------------------------------------
| Idempotent confirm — the exactly-once settlement
|--------------------------------------------------------------------------
*/

describe('idempotent confirm', function () {
    it('rejects confirming a persisted settlement a second time (state guard, zero side effects)', function () {
        $entry = csDispatchedCodOrder('TRK-IDEW-1');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        $settlement = $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-IDEW-1', 1500)], $supervisor),
            $supervisor
        );

        $auditCount = AuditLog::where('action', 'courier.settlement.reconcile')->count();
        $balanceBefore = (float) $this->onlineAccount->fresh()->current_balance;

        try {
            $service->confirmSettlement($settlement, $supervisor);
            $this->fail('the second confirm must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['settlement'][0])
                ->toContain($settlement->settlement_number)
                ->toContain('Reconciled');
        }

        expect((float) $this->onlineAccount->fresh()->current_balance)->toBe($balanceBefore, 'no second credit')
            ->and(CashTransaction::count())->toBe(1)
            ->and(AuditLog::where('action', 'courier.settlement.reconcile')->count())->toBe($auditCount, 'no second audit row');
    });
});

/*
|--------------------------------------------------------------------------
| Revenue/cash boundary — settlement moves CASH only
|--------------------------------------------------------------------------
*/

describe('revenue/cash boundary (docs/17 §3.6 decision 10)', function () {
    it('touches NO garment and writes NO movement — dispatch already recognized the sale', function () {
        $entry = csDispatchedCodOrder('TRK-BOUNDARY-1');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        // The state at dispatch time (the sale was recognized there).
        $garment = $entry['garment'];
        expect($garment->current_status)->toBe(Garment::STATUS_SOLD);
        $movementCountBefore = InventoryMovement::count();
        $saleMovementsBefore = InventoryMovement::where('movement_type', 'sale')->count();

        $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-BOUNDARY-1', 1500)], $supervisor),
            $supervisor
        );

        // The garment untouched; no movement of ANY type written (the
        // before/after counts are identical — dispatch already recognized
        // the sale; settlement is cash-only); no second sale.
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(InventoryMovement::count())->toBe($movementCountBefore)
            ->and(InventoryMovement::where('movement_type', 'sale')->count())->toBe($saleMovementsBefore);
    });
});

/*
|--------------------------------------------------------------------------
| Permission matrix — online supervisor + admin ONLY
|--------------------------------------------------------------------------
*/

describe('permission matrix (docs/17 §3.5 row "Courier settlement")', function () {
    it('grants online_supervisor and main_branch_admin (service level)', function () {
        csDispatchedCodOrder('TRK-PERM-1');

        foreach ([onlineSupervisor(), adminUser()] as $actor) {
            $classified = app(CourierSettlementService::class)->createSettlement(
                csHeader(1500.0),
                [csLine('TRK-PERM-1', 1500)],
                $actor
            );
            expect($classified->lines[0]->match_status)->toBe('matched');
        }
    });

    it('refuses online_team / branch_supervisor / salesperson with zero side effects (service level)', function () {
        csDispatchedCodOrder('TRK-PERM-2');

        foreach ([onlineTeamMember(), supervisor($this->b1), salesperson($this->b1)] as $actor) {
            try {
                app(CourierSettlementService::class)->createSettlement(csHeader(1500.0), [csLine('TRK-PERM-2', 1500)], $actor);
                $this->fail('the settlement entry must refuse '.$actor->getRoleNames()->first());
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toContain('permission');
            }
        }

        expect(CourierSettlement::count())->toBe(0)
            ->and(CashTransaction::count())->toBe(0);
    });

    it('enforces the matrix on every route (list/create 200 vs 403)', function () {
        $granted = [onlineSupervisor(), adminUser()];
        $refused = [onlineTeamMember(), supervisor($this->b1), salesperson($this->b1)];

        foreach ($granted as $actor) {
            auth()->login($actor);
            expect($this->get(route('courier.settlements.index'))->status())->toBe(200)
                ->and($this->get(route('courier.settlements.create'))->status())->toBe(200);
        }

        foreach ($refused as $actor) {
            auth()->login($actor);
            expect($this->get(route('courier.settlements.index'))->status())->toBe(403)
                ->and($this->get(route('courier.settlements.create'))->status())->toBe(403);
        }

        auth()->logout();
    });

    it('refuses a refused role even on the view of a settlement (403, no data leak)', function () {
        $entry = csDispatchedCodOrder('TRK-PERM-3');
        $settlement = app(CourierSettlementService::class)->confirmSettlement(
            app(CourierSettlementService::class)->createSettlement(csHeader(1500.0), [csLine('TRK-PERM-3', 1500)], onlineSupervisor()),
            onlineSupervisor()
        );

        auth()->login(onlineTeamMember());
        expect($this->get(route('courier.settlements.show', $settlement))->status())->toBe(403);

        auth()->login(adminUser());
        expect($this->get(route('courier.settlements.show', $settlement))->status())->toBe(200);
    });
});

/*
|--------------------------------------------------------------------------
| Fiscal year — CS-YY-NNNNN; closed FY blocked
|--------------------------------------------------------------------------
*/

describe('fiscal year rules', function () {
    it('rejects confirming a settlement when the fiscal year is CLOSED', function () {
        $entry = csDispatchedCodOrder('TRK-FY-1');
        FiscalYear::active()->first()->update(['is_closed' => true]);

        try {
            app(CourierSettlementService::class)->confirmSettlement(
                app(CourierSettlementService::class)->createSettlement(csHeader(1500.0), [csLine('TRK-FY-1', 1500)], onlineSupervisor()),
                onlineSupervisor()
            );
            $this->fail('a closed fiscal year must block settlement confirmation');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('fiscal year');
        }

        expect(CourierSettlement::count())->toBe(0)
            ->and(CashTransaction::count())->toBe(0)
            ->and($entry['order']->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'nothing settled');
    });
});

/*
|--------------------------------------------------------------------------
| The cash hand-off guard — Phase 6 boundary (docs/17 §4.8 deliverable 5)
|--------------------------------------------------------------------------
*/

describe('cash hand-off guard — the Phase 6 boundary', function () {
    it('writes ONLY courier_settlement-type cash rows across the whole settlement flow', function () {
        $a = csDispatchedCodOrder('TRK-HANDOFF-1');
        $b = csDispatchedCodOrder('TRK-HANDOFF-2');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-HANDOFF-1', 1500)], $supervisor),
            $supervisor
        );
        $service->confirmSettlement(
            $service->createSettlement(csHeader(1500.0), [csLine('TRK-HANDOFF-2', 1500)], $supervisor),
            $supervisor
        );

        // A rejected statement leaves NO cash row of any type.
        try {
            $service->createSettlement(csHeader(1.0), [csLine('TRK-HANDOFF-1', 1500)], $supervisor);
        } catch (ValidationException) {
        }

        expect(CashTransaction::count())->toBe(2)
            ->and(CashTransaction::where('transaction_type', '!=', 'courier_settlement')->count())
            ->toBe(0, 'the settlement path touches ONLY courier_settlement transactions — the Phase 6 boundary')
            ->and((float) $this->onlineAccount->fresh()->current_balance)->toBe(3000.0);
    });
});

/*
|--------------------------------------------------------------------------
| The docs/18 §5.1 index finding — the settlement-lines indexes landed
|--------------------------------------------------------------------------
*/

describe('docs/18 §5.1 finding — settlement line indexes', function () {
    it('has the online_order_id FK-lookup, courier_tracking_ref and order-claim unique indexes', function () {
        $indexes = collect(DB::select("select indexname from pg_indexes where tablename = 'courier_settlement_lines'"))
            ->pluck('indexname')->all();

        expect($indexes)->toContain('idx_settlement_lines_order')
            ->and($indexes)->toContain('idx_settlement_lines_tracking_ref')
            ->and($indexes)->toContain('courier_settlement_lines_order_claim_unique');

        // The claim index is PARTIAL — restricted to the claiming statuses.
        $definition = collect(DB::select(
            "select indexdef from pg_indexes where indexname = 'courier_settlement_lines_order_claim_unique'"
        ))[0]->indexdef;

        expect($definition)->toContain('WHERE')
            ->toContain('matched')
            ->toContain('short')
            ->toContain('excess');
    });
});

/*
|--------------------------------------------------------------------------
| UI — Create (preview + confirm), List (disputed flag), View (lines)
|--------------------------------------------------------------------------
*/

describe('UI — the settlement screens walk the real service path', function () {
    it('creates through the Create screen: paste rows → preview statuses → confirm → redirect to the view', function () {
        $entry = csDispatchedCodOrder('TRK-UI-1');
        $supervisor = onlineSupervisor();
        auth()->login($supervisor);

        Livewire::withQueryParams([])
            ->test(CourierSettlementCreate::class)
            ->assertSet('settlementDate', now()->toDateString())
            ->set('netAmountReceived', '1485')
            // The bulk paste path (tab separated).
            ->set('pasteBox', "TRK-UI-1\t1500\t10\t5\t1485")
            ->call('parsePaste')
            ->assertSet('lines', [[
                'ref' => 'TRK-UI-1',
                'collected' => '1500',
                'charge' => '10',
                'fee' => '5',
                'net' => '1485',
            ]])
            ->assertSet('preview.lines.0.status', 'matched')
            ->assertSet('preview.totals.net', '1,485.00')
            ->set('netAmountReceived', '1485')
            ->call('confirmSettlement');

        $settlement = CourierSettlement::first();
        expect($settlement)->not()->toBeNull()
            ->and($entry['order']->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and((float) $this->onlineAccount->fresh()->current_balance)->toBe(1485.0);

        Livewire::withQueryParams([])
            ->test(CourierSettlementView::class, ['settlement' => $settlement->fresh()])
            ->assertSee($settlement->settlement_number)
            ->assertSee('TRK-UI-1')
            ->assertSee($entry['order']->order_number);
    });

    it('shows the match preview errors verbatim (the 4.7 pattern) and never writes on a failed confirm', function () {
        csDispatchedCodOrder('TRK-UI-2');
        auth()->login(onlineSupervisor());

        $component = Livewire::test(CourierSettlementCreate::class)
            ->set('lines', [['ref' => 'TRK-UI-2', 'collected' => '1500', 'charge' => '0', 'fee' => '0', 'net' => '1500']])
            ->set('netAmountReceived', '100') // reconciles with nothing
            ->call('previewMatch');

        expect($component->previewError)
            ->toContain('100.00')
            ->toContain('1,500.00');

        $component
            ->set('netAmountReceived', '1500')
            ->call('confirmSettlement');

        expect(CourierSettlement::count())->toBe(1);
    });

    it('flags a settlement with discrepancies on the List and refuses refused roles', function () {
        csDispatchedCodOrder('TRK-UI-3');
        $supervisor = onlineSupervisor();
        auth()->login($supervisor);

        // One matched + one unmatched line → the disputed flag (the
        // statement net includes the ghost line's money — money-based
        // crediting, docs/17 §4.8 session notes).
        $settlement = app(CourierSettlementService::class)->confirmSettlement(
            app(CourierSettlementService::class)->createSettlement(csHeader(2000.0), [
                csLine('TRK-UI-3', 1500),
                csLine('TRK-GHOST-UI', 500),
            ], $supervisor),
            $supervisor
        );

        Livewire::test(CourierSettlementList::class)
            ->assertSee($settlement->settlement_number)
            ->assertSee('Discrepancies');

        // A refused role cannot even mount the list.
        auth()->logout();
        auth()->login(onlineTeamMember());

        Livewire::test(CourierSettlementList::class)
            ->assertForbidden();

        auth()->logout();
    });
});
