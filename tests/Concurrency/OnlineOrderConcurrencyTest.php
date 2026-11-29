<?php

/*
|--------------------------------------------------------------------------
| Session 4.2 — Real PostgreSQL contention for online-order confirmation
|--------------------------------------------------------------------------
|
| The roadmap exit criterion "online reservation contention tests green"
| (docs/11 Phase 4) — proven here with GENUINE two-connection row-lock
| contention, the same harness discipline as TransferConcurrencyTest.php
| (docs/17 §4.2 deliverable 2):
|
|   1. POS sale vs online confirmation — a competitor's in-flight sale
|      holds the garment row lock; confirmOrder genuinely BLOCKS (55P03
|      under a bounded lock_timeout), then re-validates committed state
|      and loses cleanly. The garment ends sold exactly once.
|   2. Transfer vs online confirmation — same serialization against a
|      competing physical-branch transfer reservation, both directions.
|   3. Two online orders, one garment — the loser's rollback is proven
|      ATOMIC ACROSS ITEMS: its earlier item's transfer request (real,
|      uncommitted, already created mid-transaction) is destroyed by the
|      outer rollback — no orphan reservations, no partial confirmations.
|   4. Double-confirm race — the ORDER row lock serializes two
|      confirmations; the loser fails cleanly with zero duplicates.
|   5. Lock-ordering discipline — a multi-item confirmation locks its
|      garments in ASCENDING id order regardless of item order (ADR-020).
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
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferRequest;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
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
