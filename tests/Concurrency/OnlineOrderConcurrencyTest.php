<?php

/*
|--------------------------------------------------------------------------
| Session 4.3 — Real PostgreSQL contention for cancellation & manual release
|--------------------------------------------------------------------------
|
| docs/17 §4.3 deliverable 4's spot-checks, on the same two-connection
| harness:
|
|   6. Cancel racing a POS sale of the same garment — the in-flight sale
|      holds the row lock; the cancellation genuinely BLOCKS (55P03); the
|      committed sale wins and the cancellation retry releases NOTHING
|      (the engine's per-garment guard sees the sold garment) while the
|      transfer + order still cancel cleanly. No corruption either way:
|      sold exactly once, zero release movements for the sold garment.
|   7. Manual release racing the transfer lifecycle — EXACTLY ONE release:
|      (a) release first → the engine's ownership guard skips the
|      already-released garment when the order cancellation follows;
|      (b) cancellation first → the release loses cleanly on the
|      projection ownership check ("no longer held").
|   8. Release racing an in-flight dispatch — the dispatch holds the
|      garment row lock; the release genuinely BLOCKS (55P03); after the
|      dispatch commits (garment in transit) the release retry is refused
|      with zero side effects.
|
| Note on "release racing transfer approval" (docs/17 §4.3): approval
| (TransferService::approve) takes NO garment locks and performs NO
| reservation writes — it only flips the request row — so there is no
| exactly-one race to prove against it; the contention-bearing pairs of
| the release path are release-vs-cancel (both are release paths) and
| release-vs-dispatch (the approval's continuation, which re-verifies
| every garment reservation all-or-nothing). docs/17 §4.3 is amended in
| this commit accordingly (rule 2: fix the plan when reality differs).
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach. Helpers are oo-prefixed — Pest file-scope
| functions are global, and TransferConcurrencyTest.php already defines
| the unprefixed names.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Events\OnlineOrderConfirmed;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

const OO_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    // The schema must exist. `migrate` is idempotent — it is a no-op when
    // another (RefreshDatabase) test already migrated the test database.
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    // Committed reference data — visible to BOTH connections.
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    // Second connection: same database, separate PDO session (separate
    // lock space — the contention is real row-level locking).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');
});

afterEach(function () {
    // Safety net: a leaked alt-connection lock would hang the suite — roll
    // it back BEFORE truncating, under a bounded lock_timeout.
    $alt = ooAltConnection();
    if ($alt->transactionLevel() > 0) {
        try {
            $alt->rollBack();
        } catch (Throwable $e) {
            // already closed — nothing to release
        }
    }

    DB::statement("set lock_timeout to '0'");

    $tables = collect(DB::select(
        "select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'"
    ))->pluck('tablename')->all();

    if ($tables !== []) {
        DB::statement("set lock_timeout to '2s'");
        try {
            DB::statement('truncate table '.implode(', ', $tables).' restart identity cascade');
        } finally {
            DB::statement("set lock_timeout to '0'");
        }
    }
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * The second (competitor) connection — a separate PDO session against the
 * same database.
 */
function ooAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/**
 * Hold the garment row lock on the second connection exactly the way a
 * competing in-flight transaction would: BEGIN + SELECT ... FOR UPDATE,
 * plus (optionally) an uncommitted status change and reservation marker —
 * mirroring what a competing POS sale or transfer/confirmation transaction
 * holds mid-flight.
 */
function ooHoldGarmentInFlight(Garment $garment, ?string $uncommittedStatus = null, ?int $reservationReferenceId = null): void
{
    $alt = ooAltConnection();

    $alt->beginTransaction();

    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing transaction must acquire the garment row lock');

    if ($uncommittedStatus !== null) {
        $alt->statement('update garments set current_status = ? where id = ?', [$uncommittedStatus, $garment->id]);

        // A real sale/reservation updates the projection row together with
        // the garment (InventoryMovementService) — the simulated competitor
        // mirrors both writes so the three-way spot-checks stay honest.
        $alt->statement(
            'update garment_current_stock set current_status = ? where garment_id = ?',
            [$uncommittedStatus, $garment->id],
        );
    }

    if ($reservationReferenceId !== null) {
        // Mirror what InventoryMovementService::updateProjection writes for
        // a TYPE_RESERVATION — the competing reservation's ownership marker.
        $alt->statement(
            'update garment_current_stock set reservation_reference_type = ?, reservation_reference_id = ? where garment_id = ?',
            ['transfer_request', $reservationReferenceId, $garment->id],
        );
    }
}

/**
 * Hold the ORDER row lock on the second connection exactly the way an
 * in-flight payment recording would: BEGIN + SELECT … FOR UPDATE on the
 * online_orders row, plus (optionally) the uncommitted advance_received
 * write with its evidence — mirroring the first half of a real
 * recordAdvance transaction mid-flight (Session 4.7's double-submit
 * race, docs/17 §4.7 deliverable 3).
 */
function ooHoldOrderInFlight(OnlineOrder $order, string $uncommittedPaymentStatus, ?string $evidenceMethod = null, ?string $evidenceReference = null): void
{
    $alt = ooAltConnection();

    $alt->beginTransaction();

    $rows = $alt->select('select id, payment_status from online_orders where id = ? for update', [$order->id]);
    expect($rows)->not()->toBeEmpty('the competing recording must acquire the order row lock');

    if ($evidenceReference !== null) {
        // Mirror the recording's evidence write (the CHECK constraint's
        // completeness triple — written together, the way the service
        // writes them in one update).
        $alt->statement(
            'update online_orders set payment_status = ?, advance_payment_method = ?, advance_payment_reference = ?, advance_received_at = now() where id = ?',
            [$uncommittedPaymentStatus, $evidenceMethod, $evidenceReference, $order->id],
        );

        // Mirror the recording's AUDIT row (audit is atomic with the
        // business write — the real transaction holds both). The exactly-
        // one-audit-row assertion of the race test stays meaningful: the
        // winner's audit row exists, the loser adds none.
        $alt->statement(
            'insert into audit_logs (user_id, action, category, reference_type, reference_id, previous_values, new_values, performed_at)'
            ." values (null, 'online.payment.record', 'online', 'online_order', ?, ?, ?, now())",
            [
                $order->id,
                json_encode(['payment_status' => OnlineOrder::PAYMENT_STATUS_UNPAID]),
                json_encode([
                    'payment_status' => $uncommittedPaymentStatus,
                    'advance_payment_method' => $evidenceMethod,
                    'advance_payment_reference' => $evidenceReference,
                ]),
            ],
        );
    } elseif ($uncommittedPaymentStatus !== OnlineOrder::PAYMENT_STATUS_UNPAID) {
        $alt->statement(
            'update online_orders set payment_status = ? where id = ?',
            [$uncommittedPaymentStatus, $order->id],
        );
    }
}

/**
 * Assert that the operation fails with a PostgreSQL lock timeout
 * (SQLSTATE 55P03) — i.e. it genuinely blocked on the held row lock
 * instead of proceeding or failing a validation. (Takes the test case
 * explicitly: plain Pest file-scope functions have no $this.)
 */
function ooExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".OO_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/**
 * A pending_confirmation order with one item for the product, created
 * through the real Session 4.1 service, on committed data.
 */
function ooOrderFor(Product $product): OnlineOrder
{
    $staff = onlineTeamMember();

    return app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000099',
        'payment_method' => 'cod',
        'items' => [['product_id' => $product->id, 'final_price' => 1500]],
    ], $staff);
}

/*
|--------------------------------------------------------------------------
| Test A — POS sale versus online confirmation
|--------------------------------------------------------------------------
*/

describe('real concurrency — POS sale versus online confirmation', function () {
    it('an in-flight sale holds the garment row lock, blocks the confirmation (55P03); the committed sale wins, the retry loses cleanly, the garment ends sold exactly once', function () {
        Event::fake([OnlineOrderConfirmed::class, TransferRequested::class]);

        $b1 = Branch::where('code', 'B1')->first();
        $staff = onlineTeamMember();

        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($b1, $product);
        $order = ooOrderFor($product);

        // Competing writer: an in-flight POS sale on a second connection —
        // holding the garment row lock, garment already flipped to sold
        // (uncommitted).
        ooHoldGarmentInFlight($garment, Garment::STATUS_SOLD);

        // The confirmation on the default connection must genuinely BLOCK
        // on the row lock — bounded lock_timeout turns the wait into 55P03.
        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff));

        // The in-flight sale commits — the sale won the race.
        ooAltConnection()->commit();

        // A retry re-reads the committed state and must lose cleanly —
        // never overwrite the sale. Zero partial writes from either the
        // blocked attempt or the rejected retry.
        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(ValidationException::class);

        // Three-way spot-check: garment, projection and ledger agree —
        // sold exactly once, reserved exactly never.
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
        $projection = GarmentCurrentStock::find($garment->id);
        expect($projection->current_status)->toBe(Garment::STATUS_SOLD);
        expect($projection->reservation_reference_id)->toBeNull('the confirmation never reserved the sold garment');

        expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', 'reservation')->count())->toBe(0);
        expect(TransferRequest::count())->toBe(0, 'no transfer request for a garment the confirmation lost');

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_PENDING);
        expect($order->fresh()->items()->first()->garment_id)->toBeNull();

        Event::assertNotDispatched(OnlineOrderConfirmed::class);
        Event::assertNotDispatched(TransferRequested::class);
    });
});

/*
|--------------------------------------------------------------------------
| Test B — Transfer versus online confirmation
|--------------------------------------------------------------------------
*/

describe('real concurrency — transfer versus online confirmation', function () {
    it('an in-flight transfer reservation blocks the confirmation (55P03); after rollback the confirmation wins; after a committed reservation it loses with zero orphan references', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $staff = onlineTeamMember();

        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($b1, $product);
        $order = ooOrderFor($product);

        // Step 1: contention — a competing physical transfer request holds
        // the garment row lock in-flight (uncommitted reservation marker).
        ooHoldGarmentInFlight($garment, Garment::STATUS_RESERVED, 987654);

        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff));

        // Step 2: the competing transfer ROLLS BACK (it was rejected
        // mid-flight) — the lock clears and the confirmation now succeeds.
        ooAltConnection()->rollBack();

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        expect($confirmed->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect(GarmentCurrentStock::find($garment->id)->reservation_reference_id)
            ->toBe($confirmed->items()->first()->transfer_request_id, 'the confirmation owns the reservation');

        // Step 3 (opposite direction): a COMMITTED transfer reservation
        // blocks a NEW confirmation — the reserved garment cannot be
        // claimed by an online order.
        $garment2 = availableGarmentAtBranch($b1, $product);
        $order2 = ooOrderFor($product);
        ooHoldGarmentInFlight($garment2, Garment::STATUS_RESERVED, 987655);
        ooAltConnection()->commit();

        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order2, $staff))
            ->toThrow(ValidationException::class);

        // Business invariants: exactly one active reservation per garment,
        // references point at their true owners, no orphans anywhere.
        expect(Garment::find($garment2->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect((int) GarmentCurrentStock::find($garment2->id)->reservation_reference_id)->toBe(987655);
        expect($order2->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect(TransferRequest::count())->toBe(1, 'only the winning confirmation created a transfer request');
    });
});

/*
|--------------------------------------------------------------------------
| Test C — Two online orders, one garment (atomicity across items)
|--------------------------------------------------------------------------
*/

describe('real concurrency — two online orders, one garment', function () {
    it('the losing confirmation rolls back FULLY: its earlier item transfer request is destroyed by the outer rollback, the winner claims the garment, the loser retries cleanly', function () {
        Event::fake([OnlineOrderConfirmed::class, TransferRequested::class]);

        $b1 = Branch::where('code', 'B1')->first();
        $staff = onlineTeamMember();

        $productA = Product::factory()->create();
        $productB = Product::factory()->create();

        // GA (low id, uncontested) and GX (high id, contested). Creating GA
        // first guarantees the ascending-id claim order: order A processes
        // GA (real transfer created mid-transaction) BEFORE it hits GX.
        $ga = availableGarmentAtBranch($b1, $productA);
        $gx = availableGarmentAtBranch($b1, $productB);
        expect($ga->id)->toBeLessThan($gx->id);

        $orderA = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000111',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $productA->id, 'final_price' => 1000],
                ['product_id' => $productB->id, 'final_price' => 2000],
            ],
        ], $staff);

        $orderB = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000112',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $productB->id, 'final_price' => 2000],
            ],
        ], $staff);

        // Competing writer: order B's confirmation in-flight on the ALT
        // connection — holding GX's row lock with an uncommitted reservation
        // marker (exactly what order B's real transaction holds mid-flight).
        ooHoldGarmentInFlight($gx, Garment::STATUS_RESERVED, 987777);

        // Order A's real confirmation: locks GA (ascending discipline),
        // creates GA's transfer request INSIDE the transaction, then blocks
        // on GX → 55P03 → the WHOLE transaction rolls back.
        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->confirmOrder($orderA, $staff));

        // THE atomicity proof: order A's earlier-item transfer request must
        // NOT survive — no partial confirmations, no orphan reservations.
        expect(TransferRequest::count())->toBe(0, 'order A mid-transaction transfer request was destroyed by the rollback');
        expect(InventoryMovement::where('movement_type', 'reservation')->count())->toBe(0, 'no orphan reservation movements');
        expect(GarmentCurrentStock::whereNotNull('reservation_reference_id')->count())->toBe(0, 'projection rows restored');
        expect(Garment::find($ga->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(Garment::find($gx->id)->current_status)->toBe(Garment::STATUS_AVAILABLE, 'committed state is still available (the competitor holds only uncommitted state)');

        expect($orderA->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION, 'the transient confirmed state rolled back');
        $orderA->fresh()->items->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_PENDING);
            expect($item->transfer_request_id)->toBeNull();
            expect($item->garment_id)->toBeNull();
        });
        expect(AuditLog::where('action', 'online_order.confirm')->count())->toBe(0);
        expect(AuditLog::where('action', 'transfer.request')->count())->toBe(0);
        Event::assertNotDispatched(OnlineOrderConfirmed::class);
        Event::assertNotDispatched(TransferRequested::class);

        // The competitor rolls back too — GX is genuinely free.
        ooAltConnection()->rollBack();

        // The loser retries cleanly and now wins BOTH items (exactly-one-
        // winner invariant: the winner here is order A; order B, retried,
        // would lose — the garment is reserved transfer-backed).
        $confirmed = app(OnlineOrderService::class)->confirmOrder($orderA, $staff);

        expect($confirmed->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect(TransferRequest::count())->toBe(2);
        expect(Garment::find($gx->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect((int) GarmentCurrentStock::find($gx->id)->reservation_reference_id)
            ->toBe($confirmed->items()->where('product_id', $productB->id)->first()->transfer_request_id);

        // Exactly one claim: a competing confirmation of order B on the same
        // garment now loses on committed state.
        expect(fn () => app(OnlineOrderService::class)->confirmOrder($orderB, $staff))
            ->toThrow(ValidationException::class);
        expect(TransferRequest::count())->toBe(2, 'no transfer request for the loser');
    });
});

/*
|--------------------------------------------------------------------------
| Test D — Double-confirm race
|--------------------------------------------------------------------------
*/

describe('real concurrency — double-confirm race', function () {
    it('two concurrent confirmations of the same order serialize on the order row lock — exactly one set of transfer requests exists', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $staff = onlineTeamMember();

        $product = Product::factory()->create();
        availableGarmentAtBranch($b1, $product);
        $order = ooOrderFor($product);

        // Competing writer: the first confirmation holds the ORDER row
        // lock in-flight. The second confirmation must genuinely BLOCK on
        // that row — the state guard is race-safe, not read-then-write.
        $alt = ooAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id, status from online_orders where id = ? for update', [$order->id]);
        expect($rows)->not()->toBeEmpty();

        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff));

        $alt->rollBack();

        // The first (real) confirmation succeeds.
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        expect($confirmed->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect(TransferRequest::count())->toBe(1);
        expect(InventoryMovement::where('movement_type', 'reservation')->count())->toBe(1);

        // The second confirmation is rejected by the state guard.
        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order->fresh(), $staff))
            ->toThrow(ValidationException::class);

        // Exactly ONE set of transfer requests exists afterwards.
        expect(TransferRequest::count())->toBe(1, 'no duplicate transfer requests from the race');
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);
    });
});

/*
|--------------------------------------------------------------------------
| Lock discipline — ascending garment id order
|--------------------------------------------------------------------------
*/

describe('lock discipline', function () {
    it('a multi-item confirmation acquires its garment locks in ascending id order, regardless of item order', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $staff = onlineTeamMember();

        $productP1 = Product::factory()->create();
        $productP2 = Product::factory()->create();

        // GLOW gets the LOW id but belongs to the SECOND item's product;
        // GHIGH gets the HIGH id and belongs to the FIRST item's product —
        // item order (P1 first) and lock order (GLOW first) intentionally
        // disagree.
        $glow = availableGarmentAtBranch($b2, $productP2);
        $ghigh = availableGarmentAtBranch($b1, $productP1);
        expect($glow->id)->toBeLessThan($ghigh->id);

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000113',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $productP1->id, 'final_price' => 1000],
                ['product_id' => $productP2->id, 'final_price' => 2000],
            ],
        ], $staff);

        $lockQueries = [];
        DB::listen(function ($query) use (&$lockQueries) {
            if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'garments')) {
                $lockQueries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        expect($confirmed->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);

        // The per-item guard locks: one garment per query, each with the
        // deterministic ORDER BY (mirrors TransferConcurrencyTest's
        // discipline proof) — and ACROSS the whole confirmation the locked
        // garment ids ascend, even though the item order is the reverse.
        expect(count($lockQueries))->toBeGreaterThanOrEqual(2);

        $singleGarmentLocks = collect($lockQueries)
            ->filter(fn (array $q) => str_contains($q['sql'], '"id" = ?'))
            ->values();

        expect($singleGarmentLocks->count())->toBeGreaterThanOrEqual(2, 'one ascending lock per item');
        $singleGarmentLocks->each(fn (array $q) => expect($q['sql'])->toContain('order by')
            ->and($q['sql'])->toContain('for update'));

        $lockedIds = $singleGarmentLocks->map(fn (array $q) => (int) $q['bindings'][0])->values()->all();
        expect($lockedIds)->toBe([$glow->id, $ghigh->id], 'locks acquired ascending garment id — GLOW first despite being item 2');

        // The items were still processed correctly: each item owns its
        // garment, both reserved.
        $items = $confirmed->items()->orderBy('id')->get();
        expect((int) $items[0]->garment_id)->toBe($ghigh->id);
        expect((int) $items[1]->garment_id)->toBe($glow->id);
        expect(TransferRequest::count())->toBe(2);
    });
});

/*
|--------------------------------------------------------------------------
| Helper — a confirmed order on COMMITTED data (Session 4.3 fixtures)
|--------------------------------------------------------------------------
*/

/**
 * A confirmed (transfers_pending) order with ONE item, created and
 * confirmed through the real Session 4.1 + 4.2 services on committed
 * data — the fixture for the cancellation/release contention proofs.
 * The fixture creates its own garment at the source branch (the confirm
 * step sources it deterministically — the only stock for the product).
 *
 * @return array{order: OnlineOrder, item: OnlineOrderItem, transfer: TransferRequest, garment: Garment}
 */
function ooConfirmedOrderFor(Product $product, Branch $sourceBranch): array
{
    $garment = availableGarmentAtBranch($sourceBranch, $product);

    $staff = onlineTeamMember();

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000121',
        'payment_method' => 'cod',
        'items' => [['product_id' => $product->id, 'final_price' => 1500]],
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $item = $order->items()->first();
    $transfer = TransferRequest::find($item->transfer_request_id);
    $garment = Garment::find($item->garment_id);

    expect($garment->current_status)->toBe(Garment::STATUS_RESERVED);
    expect($transfer->status)->toBe(TransferRequest::STATUS_PENDING);

    return ['order' => $order, 'item' => $item, 'transfer' => $transfer, 'garment' => $garment];
}

/*
|--------------------------------------------------------------------------
| Test E — Cancel racing a POS sale (Session 4.3 spot-check 1)
|--------------------------------------------------------------------------
*/

describe('real concurrency — cancellation versus POS sale', function () {
    it('an in-flight sale holds the garment row lock, blocks the cancellation (55P03); the committed sale wins and the cancellation retry releases NOTHING — the sold garment stays sold exactly once, the transfer + order still cancel cleanly', function () {
        $b1 = Branch::where('code', 'B1')->first();

        $product = Product::factory()->create();
        $fixture = ooConfirmedOrderFor($product, $b1);
        $garment = $fixture['garment'];
        $order = $fixture['order'];
        $transfer = $fixture['transfer'];

        // Competing writer: a POS sale in-flight on the alt connection —
        // holding the garment row lock with an uncommitted sold flip (what
        // SaleService holds mid-flight once it has won the garment). A real
        // sale's projection sync clears the reservation reference columns
        // (InventoryMovementService::updateProjection for a non-reservation
        // movement) — the simulation mirrors that too.
        ooHoldGarmentInFlight($garment, Garment::STATUS_SOLD);
        ooAltConnection()->statement(
            'update garment_current_stock set reservation_reference_type = null, reservation_reference_id = null where garment_id = ?',
            [$garment->id],
        );

        // The cancellation on the default connection must genuinely BLOCK
        // on the garment row lock (the engine's release step) — bounded
        // lock_timeout turns the wait into 55P03.
        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Cancel racing a sale'));

        // The in-flight sale commits — the sale won the race.
        ooAltConnection()->commit();

        // The cancellation RETRIES: the engine's per-garment guard sees the
        // SOLD garment (no longer reserved-for-this-request) and releases
        // NOTHING — but the transfer and the order still cancel cleanly.
        // Releasing a sold garment would be corruption; skipping is the
        // documented guard behavior (TransferService::cancel).
        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Cancel racing a sale — retry');

        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        expect($cancelled->fresh()->cancellation_reason)->toBe('Cancel racing a sale — retry');
        expect(TransferRequest::find($transfer->id)->status)->toBe(TransferRequest::STATUS_CANCELLED);

        // NO CORRUPTION — three-way spot-check: the garment is sold EXACTLY
        // once, the projection agrees, and NO release movement exists for
        // the sold garment.
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
        $projection = GarmentCurrentStock::find($garment->id);
        expect($projection->current_status)->toBe(Garment::STATUS_SOLD);
        expect($projection->reservation_reference_id)->toBeNull();

        expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', 'reservation_release')->count())
            ->toBe(0, 'a sold garment is never released');
        // NOTE: the simulated competitor writes the raw state a real sale
        // would hold mid-flight, but deliberately no ledger row — the real
        // SaleService ledger behavior is Phase 3's own coverage (the same
        // harness convention as the 4.2 tests).

        // The cancellation is audited; the engine skipped the release but
        // still audited the transfer cancel.
        expect(AuditLog::where('action', 'online_order.cancel')->where('reference_id', $order->id)->count())->toBe(1);
        expect(AuditLog::where('action', 'transfer.cancel')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| Test F — Manual release racing the transfer lifecycle (exactly-one)
|--------------------------------------------------------------------------
*/

describe('real concurrency — manual release versus transfer cancellation', function () {
    it('release-first: the committed release wins, the following order cancellation skips the released garment via the ownership guard — EXACTLY ONE release movement', function () {
        $b1 = Branch::where('code', 'B1')->first();

        $product = Product::factory()->create();
        $fixture = ooConfirmedOrderFor($product, $b1);
        $garment = $fixture['garment'];
        $item = $fixture['item'];
        $transfer = $fixture['transfer'];
        $order = $fixture['order'];

        $supervisor = onlineSupervisor();

        // The manual release commits FIRST.
        app(OnlineOrderService::class)->releaseReservation($item, $supervisor, 'Released before the order was cancelled');

        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(1);

        // The order cancellation follows — the engine's per-garment
        // ownership guard (projection reference + reserved status) SKIPS
        // the already-released garment; the transfer still cancels.
        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, $supervisor, 'Order cancelled after the manual release');

        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        expect(TransferRequest::find($transfer->id)->status)->toBe(TransferRequest::STATUS_CANCELLED);

        // EXACTLY ONE release — no double release, no ledger corruption.
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(1);
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect($item->fresh()->reservation_released_at)->not()->toBeNull('the manual flag survives the order cancellation');
    });

    it('cancellation-first: the engine wins the release, the manual release loses CLEANLY on the projection ownership check — still EXACTLY ONE release movement', function () {
        $b1 = Branch::where('code', 'B1')->first();

        $product = Product::factory()->create();
        $fixture = ooConfirmedOrderFor($product, $b1);
        $garment = $fixture['garment'];
        $item = $fixture['item'];
        $order = $fixture['order'];

        $supervisor = onlineSupervisor();

        // The order cancellation commits FIRST (the engine path releases).
        app(OnlineOrderService::class)->cancelOrder($order, $supervisor, 'Order cancelled first');

        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(1);

        // The manual release RETRIES: the projection no longer references
        // this item's transfer — clean rejection, zero side effects.
        try {
            app(OnlineOrderService::class)->releaseReservation($item->fresh(), $supervisor, 'Too late');
            $this->fail('the release must lose cleanly when the engine already released');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('no longer held');
        }

        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(1, 'still exactly one release');
        expect($item->fresh()->reservation_released_at)->toBeNull('the loser wrote nothing');
        expect(AuditLog::where('action', 'online.reservation.release')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Test G — Release racing an in-flight dispatch (55P03 + clean failure)
|--------------------------------------------------------------------------
*/

describe('real concurrency — manual release versus in-flight dispatch', function () {
    it('an in-flight dispatch holds the garment row lock, blocks the release (55P03); the committed dispatch wins and the release retry is refused with zero side effects', function () {
        $b1 = Branch::where('code', 'B1')->first();

        $product = Product::factory()->create();
        $fixture = ooConfirmedOrderFor($product, $b1);
        $garment = $fixture['garment'];
        $item = $fixture['item'];
        $transfer = $fixture['transfer'];
        $order = $fixture['order'];

        // The transfer is APPROVED (the dispatch's precondition) — approval
        // itself takes no garment locks and writes no reservation state.
        app(TransferService::class)->approve($transfer, supervisor($b1));

        // Competing writer: the APPROVED transfer's dispatch in-flight on
        // the alt connection — holding the garment row lock with an
        // uncommitted in-transit flip (exactly what TransferService::
        // dispatch holds mid-flight: reserved → in_transit + projection
        // sync with the reservation reference cleared).
        $alt = ooAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
        expect($rows)->not()->toBeEmpty('the competing dispatch must acquire the garment row lock');
        $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_IN_TRANSIT, $garment->id]);
        $alt->statement(
            'update garment_current_stock set current_status = ?, reservation_reference_type = null, reservation_reference_id = null where garment_id = ?',
            [Garment::STATUS_IN_TRANSIT, $garment->id],
        );
        // The dispatch also flips the request row (status + timestamps) —
        // mirrored for simulation fidelity.
        $alt->statement(
            'update transfer_requests set status = ?, dispatched_at = now() where id = ?',
            [TransferRequest::STATUS_DISPATCHED, $transfer->id],
        );

        // The manual release must genuinely BLOCK on the row lock.
        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->releaseReservation($item, onlineSupervisor(), 'Release racing a dispatch'));

        // The dispatch commits — the garment left the branch.
        $alt->commit();

        // The release retry: the garment is in transit and no longer
        // reserved for this transfer — refused cleanly, zero side effects.
        try {
            app(OnlineOrderService::class)->releaseReservation($item->fresh(), onlineSupervisor(), 'Release retry after dispatch');
            $this->fail('an in-transit garment must not be releasable');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('no longer held');
        }

        // Zero side effects from either blocked attempt or rejected retry.
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
        expect(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
        expect(GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBeNull();
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(0);
        expect($item->fresh()->reservation_released_at)->toBeNull();
        expect(AuditLog::where('action', 'online.reservation.release')->count())->toBe(0);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING, 'the release is not an order-level operation');
        expect(TransferRequest::find($transfer->id)->status)->toBe(TransferRequest::STATUS_DISPATCHED);
    });
});

/*
|--------------------------------------------------------------------------
| Session 4.6 — Courier dispatch contention (docs/17 §4.6 deliverable 6)
|--------------------------------------------------------------------------
|
| The dispatch is the WF-9 moment — garments leave the stock world. The
| two contention requirements of the deliverable, on the same
| two-connection harness:
|
|   9. Dispatch racing a competing write on the same garment — the
|      in-flight competitor holds the row lock; the dispatch genuinely
|      BLOCKS (55P03); the committed competitor wins and the dispatch
|      retry fails with the NAMED item — zero partial dispatch state
|      (order stays transfers_received, items keep received_at_online,
|      zero dispatch-side sale movements, zero dispatch audit rows).
|  10. Ascending-id lock proof for MULTI-ITEM dispatch (the ADR-020
|      global lock discipline — the dispatch touches its garments in
|      ascending id order regardless of item order, so it can never
|      deadlock against POS sales, confirmations, cancellations).
|
| Fixture: a committed transfers_received order driven through the REAL
| service path (create → confirm → approve → dispatch → receive) — the
| harness has no outer transaction, so every step commits.
*/

/**
 * A transfers_received order with $unitCount items on COMMITTED data —
 * the Session 4.6 dispatch-contention fixture (one garment per item at
 * the source branch; the full 4.1-4.5 service path, every step
 * committed).
 *
 * @return array{order: OnlineOrder, items: Collection<int, OnlineOrderItem>, garments: Collection<int, Garment>}
 */
function ooDispatchReadyOrder(Branch $sourceBranch, Product $product, int $unitCount): array
{
    foreach (range(1, $unitCount) as $i) {
        availableGarmentAtBranch($sourceBranch, $product);
    }

    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => 1500];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000141',
        'payment_method' => 'cod',
        'items' => $items,
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $sourceSupervisor = supervisor($sourceBranch);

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

describe('real concurrency — courier dispatch versus a competing write', function () {
    it('an in-flight competitor holds the garment row lock, blocks the dispatch (55P03); the committed competitor wins and the dispatch retry fails with the NAMED item — zero partial dispatch state', function () {
        $b1 = Branch::where('code', 'B1')->first();

        $product = Product::factory()->create();
        $fixture = ooDispatchReadyOrder($b1, $product, 1);
        $order = $fixture['order'];
        $garment = $fixture['garments'][0];

        // Competing writer: a POS sale in-flight on the alt connection —
        // holding the garment row lock with an uncommitted sold flip
        // (exactly what SaleService holds mid-flight once it has won the
        // garment; the projection sync is mirrored for fidelity).
        ooHoldGarmentInFlight($garment, Garment::STATUS_SOLD);
        ooAltConnection()->statement(
            'update garment_current_stock set reservation_reference_type = null, reservation_reference_id = null where garment_id = ?',
            [$garment->id],
        );

        // The dispatch on the default connection must genuinely BLOCK on
        // the garment row lock — bounded lock_timeout turns it into 55P03.
        ooExpectLockTimeout($this, fn () => app(OnlineOrderService::class)->dispatchToCourier(
            $order,
            onlineSupervisor(),
            'Pathao',
            'PTH-RACE',
        ));

        // The competitor commits — the sale won the race.
        ooAltConnection()->commit();

        // The dispatch RETRIES: the per-garment re-validation under the
        // lock sees the SOLD garment — the item is named exactly, and the
        // whole dispatch rolls back with ZERO side effects.
        try {
            app(OnlineOrderService::class)->dispatchToCourier(
                $order->fresh(),
                onlineSupervisor(),
                'Pathao',
                'PTH-RACE',
            );
            $this->fail('the dispatch retry must lose cleanly on the sold garment');
        } catch (ValidationException $e) {
            $message = $e->errors()['items'][0];
            expect($message)->toContain('no longer available')
                ->and($message)->toContain($garment->barcode);
        }

        // NO PARTIAL DISPATCH — the four-way zero:
        //   the order never left transfers_received;
        //   the item never left received_at_online;
        //   the dispatch wrote NO sale movement (reference online_order);
        //   the dispatch wrote NO audit row.
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED)
            ->and($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE)
            ->and(InventoryMovement::where('movement_type', 'sale')->where('reference_type', 'online_order')->count())->toBe(0)
            ->and(AuditLog::where('action', 'online_order.dispatch')->count())->toBe(0)
            ->and($order->fresh()->courier_name)->toBeNull();

        // The competitor's committed state is intact (exactly-one sale).
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
    });
});

describe('lock discipline — multi-item dispatch lock ordering', function () {
    it('a multi-item dispatch acquires its garment locks in ascending id order, regardless of item order', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();

        // Two products so the two items never share a garment pool; GLOW
        // (the low id) belongs to the SECOND item's product, GHIGH to the
        // FIRST's — item order and lock order intentionally disagree.
        $productP1 = Product::factory()->create();
        $productP2 = Product::factory()->create();

        $glow = availableGarmentAtBranch($b2, $productP2);
        $ghigh = availableGarmentAtBranch($b1, $productP1);
        expect($glow->id)->toBeLessThan($ghigh->id);

        $fixture = ooDispatchReadyOrderFixtureForTwoBranches($productP1, $productP2, $ghigh->id, $glow->id);

        $lockQueries = [];
        DB::listen(function ($query) use (&$lockQueries) {
            if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'garments')) {
                $lockQueries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier(
            $fixture['order'],
            onlineSupervisor(),
            'Pathao',
            'PTH-LOCKORDER',
        );

        expect($dispatched->fresh()->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED);

        // Both garments were locked, each via the deterministic per-garment
        // query — and ACROSS the whole dispatch the locked garment ids
        // ascend, even though the item order is the reverse.
        $singleGarmentLocks = collect($lockQueries)
            ->filter(fn (array $q) => str_contains($q['sql'], '"id" = ?'))
            ->values();

        expect($singleGarmentLocks->count())->toBeGreaterThanOrEqual(2, 'one ascending lock per item');
        $singleGarmentLocks->each(fn (array $q) => expect($q['sql'])->toContain('order by')
            ->and($q['sql'])->toContain('for update'));

        $lockedIds = $singleGarmentLocks->map(fn (array $q) => (int) $q['bindings'][0])->values()->all();
        expect($lockedIds)->toBe([$glow->id, $ghigh->id], 'locks acquired ascending garment id — GLOW first despite being item 2');

        // Both items moved: each garment sold exactly once.
        expect(InventoryMovement::where('movement_type', 'sale')->where('reference_type', 'online_order')->count())->toBe(2);
    });
});

/**
 * The two-item cross-branch dispatch fixture: item 1 pinned to $ghighId
 * (P1, B1) and item 2 to $glowId (P2, B2) via explicit per-item garment
 * overrides at confirm — so the item order and the ascending lock order
 * intentionally disagree. Everything committed (the harness has no outer
 * transaction).
 *
 * @return array{order: OnlineOrder}
 */
function ooDispatchReadyOrderFixtureForTwoBranches(Product $productP1, Product $productP2, int $ghighId, int $glowId): array
{
    $staff = onlineTeamMember();

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000151',
        'payment_method' => 'cod',
        'items' => [
            ['product_id' => $productP1->id, 'final_price' => 1000],
            ['product_id' => $productP2->id, 'final_price' => 2000],
        ],
    ], $staff);

    // Confirm with explicit garment pins: item 1 → GHIGH, item 2 → GLOW.
    $items = $order->fresh()->items()->orderBy('id')->get()->values();
    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff, [
        $items[0]->id => $ghighId,
        $items[1]->id => $glowId,
    ]);

    // Approve + dispatch + receive BOTH transfers (their source branches
    // are the garments' branches — read from the transfer rows).
    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        $sourceBranch = Branch::findOrFail($transfer->from_branch_id);
        $sourceSupervisor = supervisor($sourceBranch);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
    }

    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);

    return ['order' => $order->fresh()];
}

/*
|--------------------------------------------------------------------------
| Test G — payment recording double-submit (Session 4.7, the roadmap's
| callback-replay exit criterion on the REAL row lock)
|--------------------------------------------------------------------------
*/

describe('real concurrency — advance payment recording (Session 4.7)', function () {
    it('an in-flight advance recording holds the ORDER row lock, blocks the second recording (55P03); the committed recording wins and the retry loses cleanly on the state guard — exactly one winner, one state change, one audit row', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $product = Product::factory()->create();
        $staff = onlineTeamMember();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000999',
            'payment_method' => 'advance',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $staff);

        // Competing writer: the FIRST recording in-flight on the second
        // connection — holding the ORDER row lock (SELECT … FOR UPDATE,
        // the same primitive OnlinePaymentService::recordAdvance takes),
        // its advance_received write uncommitted. This is the real
        // double-click race: two recordings of the same unpaid order.
        ooHoldOrderInFlight($order, OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'bkash', 'TRX-RACE-WINNER');

        // The second recording on the default connection must genuinely
        // BLOCK on the order row lock — bounded lock_timeout → 55P03
        // (no simulation, a real serialization on the row).
        ooExpectLockTimeout($this, fn () => app(OnlinePaymentService::class)->recordAdvance(
            $order->fresh(),
            onlineSupervisor(),
            'bkash',
            'TRX-RACE-LOSER',
        ));

        // The in-flight recording commits — it won the race.
        ooAltConnection()->commit();

        // The retry re-reads the committed state and loses cleanly on the
        // state guard (naming the status, zero side effects) — the loser
        // can never produce a second payment, an audit row or any write.
        expect(fn () => app(OnlinePaymentService::class)->recordAdvance(
            $order->fresh(),
            onlineSupervisor(),
            'bkash',
            'TRX-RACE-LOSER',
        ))->toThrow(ValidationException::class);

        // Exactly ONE winner: the competitor's evidence; exactly ONE
        // state change and ONE audit row; the payment never moved the
        // order status (the independence contract rides the race too).
        $fresh = $order->fresh();
        expect($fresh->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($fresh->advance_payment_method)->toBe('bkash')
            ->and($fresh->advance_payment_reference)->toBe('TRX-RACE-WINNER')
            ->and($fresh->advance_received_at)->not()->toBeNull()
            ->and($fresh->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and(AuditLog::where('action', 'online.payment.record')->count())->toBe(1)
            ->and(AuditLog::where('action', 'online.payment.record')->first()->new_values['advance_payment_reference'])
            ->toBe('TRX-RACE-WINNER');
    });
});
