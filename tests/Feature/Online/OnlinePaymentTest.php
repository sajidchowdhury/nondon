<?php

/*
|--------------------------------------------------------------------------
| Session 4.7 — Online Payments: Advance / COD Tracking (Idempotent Recording)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.7 gets a named test here:
|
|  - ADVANCE HAPPY PATH: unpaid → advance_received through the REAL
|    service; the evidence triple (method / reference / received-at)
|    persisted; the FULL amount restated (rule 22 — the amount is the
|    order total by construction; the service takes no amount parameter);
|    audit `online.payment.record` inside the transaction with explicit
|    actor attribution;
|  - REPLAY / DOUBLE-SUBMIT (the roadmap exit criterion — docs/11
|    "payment callback replay test green", adapted to manual recording
|    per docs/18 §3.1): identical recording fired twice → the second is
|    rejected naming the status, exactly ONE state change, ONE audit row;
|  - FULL-ADVANCE-ONLY: no partial path exists (no amount parameter);
|    advance_amount is never altered; advance on a COD order rejected;
|    recording past unpaid rejected with the current status named;
|  - TRANSITION MAP: every illegal entry point rejected (matrix);
|    refund-family attempts point at recordRefund (the 5.6 workflow);
|    markCodPending is idempotent and COD-only, from unpaid only;
|  - COD AT CONFIRMATION (Appendix B-3): confirmOrder establishes
|    cod_pending for COD orders inside the confirm transaction (audited,
|    rollback-discarded); ADVANCE orders' payment status is NEVER touched
|    by confirmation;
|  - INDEPENDENCE MATRIX (pairwise, both directions): dispatch/deliver
|    never touch payment status; recording never moves the order status;
|  - DB BACKSTOPS (docs/16 §R5 item 3 — "application logic alone is not
|    acceptable"): the evidence-completeness CHECK rejects a half-written
|    advance_received (raw SQL bypassing the service); the reference
|    partial-unique index rejects a cross-order double-application (raw
|    SQL) while the service names the duplicate order cleanly first;
|  - PERMISSIONS (docs/17 §3.5 row "Record advance payment"):
|    online_team / online_supervisor / main_branch_admin granted;
|    branch_supervisor / salesperson refused — service AND UI;
|  - UI: the payment card (evidence display / COD hint) and the
|    record-payment modal walk the real service path (validation errors
|    render verbatim in the modal);
|  - END-TO-END MONEY STORY: an unpaid advance order at
|    transfers_received cannot dispatch (the named 4.6 rule) →
|    recordAdvance → dispatch succeeds (the precondition "checkable
|    early" contract).
|
| Fixtures: every order is driven through the REAL services (4.1–4.6).
| Direct payment_status writes appear ONLY where they simulate states no
| Phase 4 path can produce (refunded / partially_refunded / cod_settled —
| Phase 5 / 4.8 territory) or legacy rows confirmed before 4.7; each use
| documents the simulation.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderView;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->onlineBranch = Branch::where('is_online_channel', true)->first();
    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this; `pay` prefix keeps
| the names unique across Pest's global function space)
|--------------------------------------------------------------------------
*/

/**
 * A pending_confirmation order created through the REAL 4.1 service —
 * with ONE available garment at B1 for the product, so the tests that
 * drive the order through confirmation (4.2) can do so through the real
 * path (creation itself is a pure document write — the garment is simply
 * the stock reality the confirm re-validates against).
 *
 * @return array{order: OnlineOrder, product: Product, staff: User}
 */
function payOrder(string $paymentMethod, float $unitPrice = 1500.0, ?string $phone = null): array
{
    $product = Product::factory()->create();
    availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);
    $staff = onlineTeamMember();

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => $phone ?? '01712000777',
        'customer_name' => 'Payment Test Customer',
        'customer_address' => 'House 7, Road 9, Uttara, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => [['product_id' => $product->id, 'final_price' => $unitPrice]],
    ], $staff);

    return ['order' => $order, 'product' => $product, 'staff' => $staff];
}

/**
 * Drive an order to `transfers_received` through the REAL service path
 * (create → confirm → approve → dispatch → receive — the 4.1–4.5
 * services; one garment per item at the source branch).
 *
 * @return array{order: OnlineOrder, items: Collection, garments: Collection}
 */
function payTransfersReceivedOrder(string $paymentMethod): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $product = Product::factory()->create();
    availableGarmentAtBranch($b1, $product);

    $staff = onlineTeamMember();

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000888',
        'customer_name' => 'Payment Ready Customer',
        'customer_address' => 'House 2, Road 1, Mirpur, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => [['product_id' => $product->id, 'final_price' => 1500.0]],
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $sourceSupervisor = supervisor($b1);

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

    $fresh = $order->fresh();
    expect($fresh->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED, 'fixture precondition — the 4.5 gate fired');

    $freshItems = $fresh->items()->orderBy('id')->get();

    return [
        'order' => $fresh,
        'items' => $freshItems,
        'garments' => $freshItems->map(fn ($item) => Garment::findOrFail($item->garment_id)),
    ];
}

/**
 * Record the full advance through the REAL 4.7 service (bkash default).
 */
function payRecordAdvance(OnlineOrder $order, User $actor, string $method = 'bkash', string $reference = 'TRX-4.7-0001'): OnlineOrder
{
    return app(OnlinePaymentService::class)->recordAdvance($order, $actor, $method, $reference);
}

/*
|--------------------------------------------------------------------------
| Advance happy path + audit (deliverable 1)
|--------------------------------------------------------------------------
*/

describe('advance recording — happy path', function () {
    it('moves unpaid → advance_received, persists the evidence triple, restates the full amount (rule 22) and never moves the order status', function () {
        ['order' => $order] = payOrder('advance');
        $actor = onlineSupervisor();
        $statusBefore = $order->status;

        $paid = payRecordAdvance($order, $actor, 'bkash', 'TRX-BK-9911');

        expect($paid->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($paid->advance_payment_method)->toBe('bkash')
            ->and($paid->advance_payment_reference)->toBe('TRX-BK-9911')
            ->and($paid->advance_received_at)->not()->toBeNull()
            // Full advance only (rule 22): the amount was fixed at creation
            // and is NEVER altered by recording — no partial path exists
            // (the service takes no amount parameter at all).
            ->and((float) $paid->advance_amount)->toBe(1500.0)
            ->and((float) $paid->advance_amount)->toBe((float) $paid->total_amount)
            // Independence: the ORDER status never moves for a payment.
            ->and($paid->status)->toBe($statusBefore)
            ->and($paid->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
    });

    it('records on any pre-payment order status — the payment lifecycle is independent of the order lifecycle', function () {
        // A transfers_pending (confirmed) advance order is still unpaid —
        // recording is legal there.
        ['order' => $order, 'staff' => $staff] = payOrder('advance');
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        expect($confirmed->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING)
            ->and($confirmed->payment_status)->toBe(
                OnlineOrder::PAYMENT_STATUS_UNPAID,
                'confirmation never touches an ADVANCE order payment — the independence matrix'
            );

        $paid = payRecordAdvance($confirmed, onlineSupervisor(), 'nagad', 'TRX-NG-77');

        expect($paid->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($paid->advance_payment_method)->toBe('nagad')
            ->and($paid->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING, 'order status untouched');
    });

    it('audits online.payment.record inside the transaction with actor + reference + full amount', function () {
        ['order' => $order] = payOrder('advance');
        $actor = onlineTeamMember();

        payRecordAdvance($order, $actor, 'bank', 'SLIP-2026-77');

        $audit = AuditLog::where('action', 'online.payment.record')
            ->where('reference_type', 'online_order')
            ->where('reference_id', $order->id)
            ->first();

        expect($audit)->not()->toBeNull('the payment recording is audited')
            ->and($audit->category)->toBe('online')
            ->and((int) $audit->user_id)->toBe($actor->id, 'explicit actor attribution')
            ->and($audit->previous_values['payment_status'])->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and($audit->new_values['payment_status'])->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($audit->new_values['advance_payment_method'])->toBe('bank')
            ->and($audit->new_values['advance_payment_reference'])->toBe('SLIP-2026-77')
            ->and((float) $audit->new_values['advance_amount'])->toBe(1500.0)
            // The staff-entered reference is stored as-is (not gateway-
            // sensitive — docs/17 §4.7 deliverable 1).
            ->and($audit->new_values['advance_payment_reference'])->toBe('SLIP-2026-77');
    });
});

/*
|--------------------------------------------------------------------------
| Replay / double-submit — THE roadmap exit criterion
|--------------------------------------------------------------------------
*/

describe('replay / double-submit safety (the callback-replay exit criterion)', function () {
    it('an IDENTICAL recording fired twice is rejected: exactly one state change, one audit row, evidence untouched', function () {
        ['order' => $order] = payOrder('advance');
        $actor = onlineSupervisor();

        // First recording — succeeds.
        $paid = payRecordAdvance($order, $actor, 'bkash', 'TRX-REPLAY-1');
        expect($paid->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($paid->advance_received_at)->not()->toBeNull();
        $receivedAt = $paid->advance_received_at;

        // The replay — the same order, same method, same reference.
        try {
            payRecordAdvance($order->fresh(), $actor, 'bkash', 'TRX-REPLAY-1');
            $this->fail('the replayed recording must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])
                ->toContain('already past the unpaid state')
                ->toContain('Advance received')
                ->toContain('single-shot');
        }

        // Exactly ONE state change: the status is still the first
        // recording's outcome, the evidence still the first recording's.
        $fresh = $order->fresh();
        expect($fresh->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($fresh->advance_payment_reference)->toBe('TRX-REPLAY-1')
            ->and($fresh->advance_received_at)->toEqual($receivedAt, 'the replay wrote nothing');

        // Exactly ONE audit row.
        expect(AuditLog::where('action', 'online.payment.record')
            ->where('reference_id', $order->id)
            ->count())->toBe(1, 'the replay left no second audit row — the Phase 4 callback-replay criterion');
    });

    it('a DIFFERENT reference on an already-paid order is rejected the same way (the state guard is the first line, replay shape aside)', function () {
        ['order' => $order] = payOrder('advance');
        payRecordAdvance($order, onlineSupervisor(), 'bkash', 'TRX-FIRST');

        try {
            payRecordAdvance($order->fresh(), onlineSupervisor(), 'nagad', 'TRX-SECOND');
            $this->fail('a second recording under a different reference must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])->toContain('Advance received');
        }

        expect($order->fresh()->advance_payment_reference)->toBe('TRX-FIRST')
            ->and(AuditLog::where('action', 'online.payment.record')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| DB backstops — docs/16 §R5 item 3 ("application logic alone is not acceptable")
|--------------------------------------------------------------------------
*/

describe('DB backstops — CHECK constraint + reference unique index', function () {
    it('the evidence-completeness CHECK makes a half-written advance_received structurally uncommittable — even bypassing the service', function () {
        ['order' => $order] = payOrder('advance');

        // Raw SQL "bug": flip the status without any evidence — exactly
        // the class of write the state guard alone cannot exclude. Nested
        // DB::transaction = a SAVEPOINT: the failed statement rolls back
        // to the savepoint (the wrapper transaction stays healthy) and
        // the QueryException still propagates.
        expect(fn () => DB::transaction(fn () => DB::statement(
            'update online_orders set payment_status = ? where id = ?',
            [OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, $order->id],
        )))->toThrow(QueryException::class);

        // The row is untouched (the statement failed atomically).
        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and($order->fresh()->advance_payment_reference)->toBeNull();
    });

    it('the reference partial-unique index rejects a cross-order double-application bypassing the service (the idempotency key)', function () {
        ['order' => $first] = payOrder('advance', phone: '01712000001');
        payRecordAdvance($first, onlineSupervisor(), 'bkash', 'TRX-SHARED');

        ['order' => $second] = payOrder('advance', phone: '01712000002');

        // Raw SQL on the SECOND order with the FIRST order's reference —
        // no per-order guard can see this; the index must (savepoint-
        // wrapped — see the CHECK test above).
        expect(fn () => DB::transaction(fn () => DB::statement(
            'update online_orders set payment_status = ?, advance_payment_method = ?, advance_payment_reference = ?, advance_received_at = now() where id = ?',
            [OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'bkash', 'TRX-SHARED', $second->id],
        )))->toThrow(QueryException::class);
    });

    it('the service NAMES the cross-order duplicate cleanly before the index has to fire', function () {
        ['order' => $first] = payOrder('advance', phone: '01712000003');
        payRecordAdvance($first, onlineSupervisor(), 'bkash', 'TRX-DUP-1');

        ['order' => $second] = payOrder('advance', phone: '01712000004');

        try {
            payRecordAdvance($second, onlineSupervisor(), 'bkash', 'TRX-DUP-1');
            $this->fail('a reference already recorded on another order must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['reference'][0])
                ->toContain('already recorded on order')
                ->toContain($first->order_number);
        }

        expect($second->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and(AuditLog::where('action', 'online.payment.record')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| Full-advance-only + method/reference validation + named rejections
|--------------------------------------------------------------------------
*/

describe('full-advance-only + input validation', function () {
    it('rejects an unknown payment method and an empty / over-length reference with zero side effects', function () {
        ['order' => $order] = payOrder('advance');

        foreach (['', '  ', 'card', 'BKaSh!', 'rocket'] as $badMethod) {
            try {
                payRecordAdvance($order, onlineSupervisor(), $badMethod, 'TRX-X');
                $this->fail("method [{$badMethod}] must be rejected");
            } catch (ValidationException $e) {
                expect($e->errors()['method'][0])->toContain('must be one of');
            }
        }

        try {
            payRecordAdvance($order, onlineSupervisor(), 'bkash', '   ');
            $this->fail('an empty reference must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['reference'][0])->toContain('mandatory');
        }

        try {
            payRecordAdvance($order, onlineSupervisor(), 'bkash', str_repeat('R', 101));
            $this->fail('an over-length reference must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['reference'][0])->toContain('100 characters or fewer');
        }

        // Zero side effects from every rejected attempt; the reference is
        // stored trimmed when the recording finally succeeds.
        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and(AuditLog::where('action', 'online.payment.record')->count())->toBe(0);

        $paid = payRecordAdvance($order, onlineSupervisor(), '  BKASH  ', '  TRX-TRIM-9  ');
        expect($paid->advance_payment_method)->toBe('bkash')
            ->and($paid->advance_payment_reference)->toBe('TRX-TRIM-9');
    });

    it('rejects advance recording on a COD order (the method rule, named)', function () {
        ['order' => $order, 'staff' => $staff] = payOrder('cod');
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        expect($confirmed->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        try {
            payRecordAdvance($confirmed, onlineSupervisor(), 'bkash', 'TRX-COD-1');
            $this->fail('recording an advance on a COD order must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment_method'][0])
                ->toContain('Advance payments can only be recorded on advance orders')
                ->toContain('COD');
        }

        expect($confirmed->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING)
            ->and($confirmed->fresh()->advance_payment_reference)->toBeNull()
            ->and(AuditLog::where('action', 'online.payment.record')->count())->toBe(0);
    });

    it('rejects recording on an already-recorded / settled / refund-family status, each with the CURRENT status named; refund attempts point at recordRefund (the 5.6 workflow)', function () {
        $service = app(OnlinePaymentService::class);

        // advance_received (the replay path, covered above) — plus the
        // refund-family states, preset through the documented helper
        // (Session 5.6: refund statuses now carry the DB-enforced refund
        // evidence — migration 000074's CHECK — so the simulation rides
        // the helper, not a bare flip; cod_settled = 4.8's terminal — the
        // map must reject them all as recording sources).
        ['order' => $refunded] = payOrder('advance', phone: '01712000011');
        $refunded = presetPayStatus($refunded, OnlineOrder::PAYMENT_STATUS_REFUNDED);

        try {
            payRecordAdvance($refunded, onlineSupervisor(), 'bkash', 'TRX-R1');
            $this->fail('recording from refunded must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])
                ->toContain('Refunded')
                ->toContain('recordRefund');
        }

        ['order' => $partially] = payOrder('advance', phone: '01712000012');
        $partially = presetPayStatus($partially, OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED);

        try {
            payRecordAdvance($partially, onlineSupervisor(), 'bkash', 'TRX-R2');
            $this->fail('recording from partially_refunded must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])
                ->toContain('Partially refunded')
                ->toContain('recordRefund');
        }

        // COD-settled attempts go through the same map on a COD order
        // (the method rule names the order type first — the map's order
        // reflects the entry point's contract).
        ['order' => $cod] = payOrder('cod', phone: '01712000013');
        $cod->forceFill(['payment_status' => OnlineOrder::PAYMENT_STATUS_COD_SETTLED])->save();
        try {
            payRecordAdvance($cod, onlineSupervisor(), 'bkash', 'TRX-R3');
            $this->fail('recording on a COD order must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment_method'][0])->toContain('COD');
        }

        expect(AuditLog::where('action', 'online.payment.record')->count())->toBe(0, 'zero side effects across every rejected attempt');
    });
});

/*
|--------------------------------------------------------------------------
| COD — markCodPending at confirmation (Appendix B-3) + idempotency
|--------------------------------------------------------------------------
*/

describe('cod_pending — established at confirmation (Appendix B-3)', function () {
    it('confirmOrder establishes cod_pending for a COD order inside the confirm transaction, audited', function () {
        ['order' => $order, 'staff' => $staff] = payOrder('cod');
        expect($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        expect($confirmed->payment_status)->toBe(
            OnlineOrder::PAYMENT_STATUS_COD_PENDING,
            'the payment lifecycle starts at confirmation — as early as the data allows'
        )
            ->and($confirmed->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING)
            ->and($confirmed->advance_payment_method)->toBeNull()
            ->and($confirmed->advance_payment_reference)->toBeNull()
            ->and($confirmed->advance_received_at)->toBeNull();

        $audit = AuditLog::where('action', 'online.payment.cod_pending')
            ->where('reference_id', $order->id)
            ->first();
        expect($audit)->not()->toBeNull('the establishment is audited with actor attribution')
            ->and((int) $audit->user_id)->toBe($staff->id)
            ->and($audit->previous_values['payment_status'])->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and($audit->new_values['payment_status'])->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);
    });

    it('confirmation NEVER touches an advance order payment (unpaid stays unpaid) — the pairwise matrix', function () {
        ['order' => $order, 'staff' => $staff] = payOrder('advance');

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        expect($confirmed->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and($confirmed->advance_received_at)->toBeNull()
            ->and(AuditLog::where('action', 'online.payment.cod_pending')->count())->toBe(0);
    });

    it('markCodPending is idempotent: an already-cod_pending order returns untouched (no write, no audit)', function () {
        ['order' => $order, 'staff' => $staff] = payOrder('cod');
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        $auditsBefore = AuditLog::where('action', 'online.payment.cod_pending')->count();
        $updatedAt = $confirmed->updated_at;

        $result = app(OnlinePaymentService::class)->markCodPending($confirmed->fresh(), $staff);

        expect($result->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING)
            ->and($result->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING, 'order status untouched')
            ->and($result->updated_at)->toEqual($updatedAt, 'the idempotent re-run wrote nothing')
            ->and(AuditLog::where('action', 'online.payment.cod_pending')->count())->toBe($auditsBefore);
    });

    it('markCodPending rejects non-COD orders and past-unpaid states with the current status named', function () {
        $service = app(OnlinePaymentService::class);

        // On an advance order.
        ['order' => $advance] = payOrder('advance', phone: '01712000021');
        try {
            $service->markCodPending($advance, onlineTeamMember());
            $this->fail('cod_pending on an advance order must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment_method'][0])
                ->toContain('COD orders')
                ->toContain('advance');
        }

        // Past the unpaid edge (cod_settled is 4.8's terminal — preset as
        // the documented simulation).
        ['order' => $settled] = payOrder('cod', phone: '01712000022');
        $settled->forceFill(['payment_status' => OnlineOrder::PAYMENT_STATUS_COD_SETTLED])->save();

        try {
            $service->markCodPending($settled, onlineTeamMember());
            $this->fail('cod_pending from cod_settled must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])
                ->toContain('only be established from unpaid')
                ->toContain('COD settled');
        }

        expect(AuditLog::where('action', 'online.payment.cod_pending')->count())->toBe(0);
    });

    it('a rolled-back confirmation discards the cod_pending establishment with it (audit is atomic with the business write)', function () {
        // Failure injection AFTER the establishment (the 4.2 harness
        // pattern): an anonymous OnlinePaymentService subclass runs the
        // REAL markCodPending (cod_pending + its audit write inside the
        // confirm transaction) and then explodes — the OUTER confirm
        // transaction rolls back, and the establishment must roll back
        // with it. No orphan cod_pending, no orphan payment audit.
        ['order' => $order, 'staff' => $staff] = payOrder('cod', phone: '01712000023');

        $real = new OnlinePaymentService;
        $this->instance(OnlinePaymentService::class, new class($real) extends OnlinePaymentService
        {
            public function __construct(private OnlinePaymentService $inner) {}

            public function markCodPending(OnlineOrder $order, ?User $actor = null): OnlineOrder
            {
                $this->inner->markCodPending($order, $actor);

                throw new RuntimeException('simulated post-establishment failure');
            }
        });

        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(RuntimeException::class);

        // NOTHING persisted: no status, no transfer, no cod_pending, no
        // payment audit — the establishment rolled back with the confirm.
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and(TransferRequest::count())->toBe(0)
            ->and(AuditLog::where('action', 'online.payment.cod_pending')->count())->toBe(0)
            ->and(AuditLog::where('action', 'online_order.confirm')->count())->toBe(0)
            ->and(GarmentCurrentStock::whereNotNull('reservation_reference_id')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Independence matrix — pairwise, both directions
|--------------------------------------------------------------------------
*/

describe('independence matrix — payment and order lifecycles never derive each other', function () {
    it('dispatch and delivery NEVER touch payment status (real paths: cod_pending and advance_received ride through unchanged)', function () {
        $service = app(OnlineOrderService::class);

        // COD: cod_pending (established at confirm) → dispatch → deliver.
        $cod = payTransfersReceivedOrder('cod');
        expect($cod['order']->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        $dispatchedCod = $service->dispatchToCourier($cod['order'], onlineSupervisor(), 'Pathao', 'PTH-IND-1');
        expect($dispatchedCod->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'dispatch never derives payment');

        $deliveredCod = $service->markDelivered($dispatchedCod, onlineTeamMember());
        expect($deliveredCod->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'delivery never derives payment — settlement is 4.8');

        // Advance: advance_received (recorded via 4.7) → dispatch → deliver.
        $advance = payTransfersReceivedOrder('advance');
        expect($advance['order']->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);
        $paid = payRecordAdvance($advance['order'], onlineSupervisor(), 'bkash', 'TRX-IND-A');

        $dispatchedAdvance = $service->dispatchToCourier($paid, onlineSupervisor(), 'RedX', 'RX-IND-1');
        expect($dispatchedAdvance->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'dispatch never derives payment');

        $deliveredAdvance = $service->markDelivered($dispatchedAdvance, onlineTeamMember());
        expect($deliveredAdvance->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'delivery never derives payment');
    });

    it('a payment recording NEVER moves the order status — and vice versa every order transition rides over an unpaid advance payment', function () {
        // Payment → order: recording on a pending_confirmation order
        // leaves the order pending_confirmation (asserted in the happy
        // path + transfers_pending case above). Order → payment: the
        // confirm / transfer lifecycle of an ADVANCE order leaves the
        // payment unpaid (asserted pairwise above). This test pins the
        // remaining pair: the LEGACY unpaid COD rides the FULL order
        // lifecycle without any payment derivation (the 4.6 rule-2
        // amendment premise, kept honest for pre-4.7 rows).
        $cod = payTransfersReceivedOrder('cod');
        $legacy = presetPayStatus($cod['order'], OnlineOrder::PAYMENT_STATUS_UNPAID);

        $service = app(OnlineOrderService::class);
        $dispatched = $service->dispatchToCourier($legacy, onlineSupervisor(), 'Sundarban', 'SB-IND-2');
        $delivered = $service->markDelivered($dispatched, onlineTeamMember());

        expect($delivered->status)->toBe(OnlineOrder::STATUS_DELIVERED)
            ->and($delivered->payment_status)->toBe(
                OnlineOrder::PAYMENT_STATUS_UNPAID,
                'an order can reach delivered while its payment stayed unpaid — the lifecycles are independent'
            );
    });
});

/**
 * Documented legacy pre-set: an order confirmed BEFORE 4.7 carries
 * payment_status unpaid; the precondition matrix must keep accepting it.
 *
 * Session 5.6 rule-7 amendment: the refund-family statuses now carry the
 * DB-enforced refund evidence (migration 000074's
 * online_orders_refund_evidence_check — a bare flip is structurally
 * uncommittable), so the simulation supplies the rail + timestamp the
 * CHECK demands (the reference stays null — cash rails carry none; the
 * evidence is the simulation's, not a business write).
 */
function presetPayStatus(OnlineOrder $order, string $paymentStatus): OnlineOrder
{
    $evidence = in_array($paymentStatus, [OnlineOrder::PAYMENT_STATUS_REFUNDED, OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED], true)
        ? ['refund_method' => 'cash', 'refunded_at' => now()]
        : [];

    $order->forceFill($evidence + ['payment_status' => $paymentStatus])->save();

    return $order->fresh();
}

/*
|--------------------------------------------------------------------------
| End-to-end money story — the dispatch precondition "checkable early"
|--------------------------------------------------------------------------
*/

describe('end-to-end — the unpaid-advance dispatch rule closed by the real recording', function () {
    it('an unpaid advance order at transfers_received cannot dispatch (named rule); recordAdvance unlocks the dispatch', function () {
        $fixture = payTransfersReceivedOrder('advance');
        $order = $fixture['order'];
        $garments = $fixture['garments'];
        $service = app(OnlineOrderService::class);

        expect($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);

        try {
            $service->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-MONEY-1');
            $this->fail('an unpaid advance order must not dispatch');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])->toContain('advance payment is recorded');
        }

        // Zero side effects from the rejected dispatch.
        expect(Garment::find($garments[0]->id)->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(AuditLog::where('action', 'online_order.dispatch')->count())->toBe(0);

        // The real recording unlocks the dispatch (the precondition was
        // checkable since confirmation — cod_pending's advance mirror).
        $paid = payRecordAdvance($order, onlineTeamMember(), 'bkash', 'TRX-MONEY-1');
        $dispatched = $service->dispatchToCourier($paid, onlineSupervisor(), 'Pathao', 'PTH-MONEY-2');

        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($dispatched->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and(Garment::find($garments[0]->id)->current_status)->toBe(Garment::STATUS_SOLD)
            // The sanctioned sale path carried the order reference (WF-9).
            ->and(InventoryMovement::where('garment_id', $garments[0]->id)
                ->where('movement_type', InventoryMovement::TYPE_SALE)
                ->where('reference_type', 'online_order')
                ->where('reference_id', $order->id)
                ->exists())->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| Permission matrix — docs/17 §3.5 row "Record advance payment"
|--------------------------------------------------------------------------
*/

describe('permissions — the payment-recording matrix', function () {
    it('online_team / online_supervisor / admin may record the advance (service level)', function () {
        $phones = ['online_team' => '01712000301', 'online_supervisor' => '01712000302', 'main_branch_admin' => '01712000303'];

        foreach ([
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
            'main_branch_admin' => adminUser(),
        ] as $role => $actor) {
            ['order' => $order] = payOrder('advance', phone: $phones[$role]);

            $paid = payRecordAdvance($order, $actor, 'bkash', "TRX-PERM-{$role}");

            expect($paid->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, "role {$role} records")
                ->and((int) AuditLog::where('action', 'online.payment.record')
                    ->where('reference_id', $order->id)
                    ->first()->user_id)->toBe($actor->id);
        }
    });

    it('branch roles are refused by the policy — zero side effects', function () {
        ['order' => $order] = payOrder('advance');

        foreach ([supervisor($this->b1), salesperson($this->b1)] as $roleUser) {
            try {
                payRecordAdvance($order, $roleUser, 'bkash', 'TRX-DENIED');
                $this->fail('branch roles must not record payments');
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toContain('permission to record online order payments');
            }
        }

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID, 'zero side effects')
            ->and(AuditLog::where('action', 'online.payment.record')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| UI — the payment card + record-payment modal (deliverable 2)
|--------------------------------------------------------------------------
*/

describe('UI — payment card and record modal', function () {
    it('walks the record-advance flow through the modal: the service validation renders verbatim, success shows the evidence', function () {
        ['order' => $order] = payOrder('advance');

        Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order])
            ->assertSee('Record advance payment')
            ->call('openRecordPayment')
            ->assertSet('showPaymentModal', true)
            // The service rejects an empty reference — the modal renders
            // the named error verbatim (the 4.2 contract).
            ->call('recordAdvancePayment')
            ->assertSet('showPaymentModal', true)
            ->assertSee('payment reference is mandatory')
            ->set('advancePaymentMethod', 'nagad')
            ->set('advancePaymentReference', 'TRX-UI-77')
            ->call('recordAdvancePayment')
            ->assertSet('showPaymentModal', false)
            ->assertSee('Advance payment recorded');

        // The card now shows the recorded evidence.
        Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->assertSee('Nagad')
            ->assertSee('TRX-UI-77')
            ->assertDontSee('Record advance payment', 'the single-shot recording is done');

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($order->fresh()->advance_payment_method)->toBe('nagad')
            ->and($order->fresh()->advance_payment_reference)->toBe('TRX-UI-77');
    });

    it('shows the COD settlement hint for COD orders and no record button', function () {
        ['order' => $order, 'staff' => $staff] = payOrder('cod');
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderView::class, ['order' => $confirmed])
            ->assertSee('COD pending')
            ->assertSee('settles via the courier settlement')
            ->assertDontSee('Record advance payment');
    });

    it('hides the record action from branch roles (presentation guard) — they cannot even view the order', function () {
        ['order' => $order] = payOrder('advance');

        Livewire::actingAs(supervisor($this->b1))
            ->test(OnlineOrderView::class, ['order' => $order])
            ->assertForbidden();
    });
});
