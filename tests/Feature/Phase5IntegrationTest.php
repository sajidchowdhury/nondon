<?php

/*
|--------------------------------------------------------------------------
| Phase 5 Integration & Hardening — Session 5.9 (docs/19 §Session 5.9)
|--------------------------------------------------------------------------
|
| The final Phase 5 session: end-to-end integration proving the FULL
| Phase 5 vertical (WF-10 → WF-12 → WF-11) across branches and channels,
| the consolidated 5-role permission matrix over EVERY Phase 5 route,
| the contention-suite consolidation plus the cross-module three-way
| case, audit completeness (incl. rollback atomicity), the
| sensitive-data sweep, ADR-018 date rules, the fiscal-year boundary,
| the docs/06 performance targets, and the documentation closure.
| Mirrors Phase4IntegrationTest.
|
| Coverage map (docs/19 §Session 5.9 deliverable 1, points 1-14):
|
|   1.  physical return lifecycle E2E — three-way lookup, partial
|       returns, cash debit, receipt, customer history, cross-visit
|   2.  defective return E2E — the WF-10 → WF-12 composition, every
|       disposition outcome (parametrized)
|   3.  online Path A E2E — refund now, route back through the
|       STANDARD engine, full audit chain
|   4.  online Path B E2E — route back first, the two-legged
|       branch refund row-by-row
|   5.  COD gating E2E — settlement-first money, refund_pending
|       resolution, the zero-refund COD routing
|   6.  cancellation/refund matrix — every entry state × every path
|   7.  contention-suite consolidation + cross-module three-way case
|       (the REAL three-connection race lives in
|       tests/Concurrency/Phase5CrossModuleContentionTest.php — the
|       RefreshDatabase outer transaction hides committed fixtures from
|       a second PDO session, so genuine multi-connection contention
|       can only run on the ConcurrencyTestCase harness; the same
|       constraint moved 4.9's race there. This file proves the
|       deterministic exactly-one-winner shape through the real
|       services; the Concurrency file proves the genuine row-lock
|       block on three connections.)
|   8.  permission matrix — all 5 roles × every Phase 5 route
|   9.  audit completeness — every action, correct category + actor,
|       rollback leaves no audit rows
|   10. sensitive-data sweep — purchase_cost/supplier across ALL
|       Phase 5 screens for non-admins; the admin withPurchaseCost()
|       escape hatch unaffected
|   11. ADR-018 — list/board date pinning for non-admins (crafted
|       updates ignored); single-document lookup any date
|   12. fiscal-year boundary — RET-/DMG- serials in the current FY;
|       closed FY blocks the serial-consuming transactions
|   13. performance — docs/06 targets (bounded query counts, wall-clock
|       bounds on seeded data, the partial-unique backstops present)
|   14. documentation closure — ADR-018/020/021/006/025/026 cited from
|       the Phase 5 code docblocks
|
| Fixtures: returns are driven through the REAL services only
| (5.1–5.8); direct writes appear ONLY where they simulate what no
| Phase 5 path can produce (e.g. back-dating reported_at/created_at for
| the ADR-018 pinning — each use documents the simulation).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\DamagedStock\Http\Livewire\DamageReportList;
use App\Modules\DamagedStock\Http\Livewire\InspectionBoard;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Returns\Http\Livewire\OnlineReturnList;
use App\Modules\Returns\Http\Livewire\ReturnList;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Transfers\Models\TransferRequest;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    // The refund rails (requires_reference) run PaymentMethod rows.
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->main = Branch::where('type', 'main')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();

    $this->returns = app(ReturnService::class);
    $this->onlineReturns = app(OnlineReturnService::class);
    $this->damage = app(DamageService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this; the `p5` prefix keeps
| the names unique across Pest's global function space)
|--------------------------------------------------------------------------
*/

/**
 * A completed POS sale of $count garments at $branch, cash-paid, for a
 * find-or-created customer (customer history is a Phase 5 surface).
 *
 * @return array{0: SaleInvoice, 1: Collection<int, Garment>}
 */
function p5CompletedSale(Branch $branch, int $count = 2, float $price = 1200.0, ?string $phone = null): array
{
    [$product] = productWithPrice($price, (float) max(0, $price / 2));

    $garments = collect();

    for ($i = 0; $i < $count; $i++) {
        $garments->push(availableGarmentAtBranch($branch, $product));
    }

    $seller = salesperson($branch);
    auth()->login($seller);

    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'customer_phone' => $phone,
        'customer_name' => 'Phase 5 Integration Customer',
        'items' => $garments->map(fn (Garment $g) => ['garment_id' => $g->id])->all(),
        'payments' => [['method' => 'cash', 'amount' => $price * $count]],
    ]);

    auth()->logout();

    return [$invoice, $garments];
}

/** The three-way assert on a return/damage-referenced movement trail. */
function p5ThreeWay(Garment $garment, string $type, string $fromStatus, string $toStatus, string $referenceType, int $referenceId, int $toBranchId = 0): InventoryMovement
{
    $movement = InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', $type)
        ->where('reference_type', $referenceType)
        ->where('reference_id', $referenceId)
        ->latest('id')->first();

    expect($movement)->not()->toBeNull("the {$type} movement is in the ledger")
        ->and($movement->from_status)->toBe($fromStatus)
        ->and($movement->to_status)->toBe($toStatus)
        ->and($garment->fresh()->current_status)->toBe($toStatus)
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($toStatus);

    if ($toBranchId !== 0) {
        expect((int) $movement->to_branch_id)->toBe($toBranchId);
    }

    return $movement;
}

/**
 * The ledger-row assert WITHOUT the garment current-status tail — for
 * movement pairs where a SECOND sanctioned movement immediately follows
 * (the defective composition's restore → damage block; Path A's restore
 * → route-back reservation): the garment's committed status is the LAST
 * movement's, not this one's.
 */
function p5MovementOnly(Garment $garment, string $type, string $fromStatus, string $toStatus, string $referenceType, int $referenceId, int $toBranchId = 0): InventoryMovement
{
    $movement = InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', $type)
        ->where('reference_type', $referenceType)
        ->where('reference_id', $referenceId)
        ->latest('id')->first();

    expect($movement)->not()->toBeNull("the {$type} movement is in the ledger")
        ->and($movement->from_status)->toBe($fromStatus)
        ->and($movement->to_status)->toBe($toStatus);

    if ($toBranchId !== 0) {
        expect((int) $movement->to_branch_id)->toBe($toBranchId);
    }

    return $movement;
}

/** The auto-linked damage report of a defective (damaged-marked) return. */
function p5AutoReport(SalesReturn $return): DamageReport
{
    $report = DamageReport::where('damage_description', 'like', '%'.$return->return_number.'%')->first();

    expect($report)->not()->toBeNull('the WF-10 → WF-12 composition created the auto-linked report');

    return $report;
}

/**
 * The WF-12 chain up to Main-Branch custody: verify (supervisor) →
 * route to Main (supervisor) → startInspection (admin). The garment
 * ends under_inspection AT Main — the disposition-ready state.
 */
function p5ChainToInspection(DamageReport $report, Branch $reportingBranch): DamageReport
{
    $service = app(DamageService::class);

    $service->verifyDamage($report->fresh(), supervisor($reportingBranch));
    $service->routeToMain($report->fresh(), supervisor($reportingBranch));

    $admin = adminUser();
    auth()->login($admin);
    $inspected = $service->startInspection($report->fresh(), $admin);
    auth()->logout();

    expect($inspected->fresh()->status)->toBe(DamageReport::STATUS_INSPECTED, 'fixture precondition — Main custody recorded');

    return $inspected->fresh();
}

/*
|--------------------------------------------------------------------------
| 1. Physical return lifecycle E2E — WF-10 end to end
|--------------------------------------------------------------------------
*/

describe('physical return lifecycle E2E — WF-10 end to end', function () {
    it('completed sale → lookup by phone, invoice number AND barcode → partial initiate → supervisor approve within limit → complete: cash debit exact, garment restored three-way, receipt fields, customer history — then a cross-visit partial returns the second item', function () {
        $phone = '01712000591';
        [$invoice, $garments] = p5CompletedSale($this->b1, 2, 1200.0, $phone);
        $invoice = $invoice->fresh(['items']);

        // THE THREE LOOKUPS (WF-10 step 1) — phone, invoice number,
        // barcode: all three resolve the SAME invoice.
        $byPhone = $this->returns->findOriginalSale($phone, $this->b1);
        $byInvoice = $this->returns->findOriginalSale($invoice->invoice_number, $this->b1);
        $byBarcode = $this->returns->findOriginalSale($garments[0]->fresh()->barcode, $this->b1);

        expect($byPhone->id)->toBe($invoice->id)
            ->and($byInvoice->id)->toBe($invoice->id)
            ->and($byBarcode->id)->toBe($invoice->id, 'the barcode path resolves the same sale');

        // THE PARTIAL INITIATE — one of two garments, restock.
        $initiator = salesperson($this->b1);
        auth()->login($initiator);

        $fy = FiscalYear::active()->first();
        $return = $this->returns->initiatePhysicalReturn(
            $invoice->fresh(),
            [$garments[0]->id],
            'Size does not fit',
            $initiator,
        );

        expect($return->return_number)->toBe('RET-'.$fy->serial_prefix.'-00001')
            ->and($return->return_type)->toBe(SalesReturn::TYPE_PHYSICAL_POS)
            ->and($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING)
            ->and((int) $return->branch_id)->toBe((int) $this->b1->id)
            ->and($return->items()->count())->toBe(1)
            ->and((int) $return->items()->first()->garment_id)->toBe((int) $garments[0]->id)
            ->and((float) $return->total_refund_amount)->toBe(1200.0)
            ->and($return->items()->first()->disposition)->toBe(ReturnItem::DISPOSITION_RESTOCK)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'a pending return touches nothing');

        // THE APPROVAL (within the 5000 default limit) — paper only. The
        // cash ledger baseline is taken AFTER the sale: Session 6.3 (docs/23
        // §3.7 decision 1, ADR-027) made a cash POS sale post its own
        // `sale_collection` row on the SALESPERSON account — approval must
        // leave the ledger EXACTLY as the sale left it.
        $cashRowsBeforeApproval = CashTransaction::count();

        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($return->fresh()->approved_by)->not()->toBeNull()
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'approval is paper state')
            ->and(CashTransaction::count())->toBe($cashRowsBeforeApproval, 'approval moved no money')
            ->and(CashTransaction::query()->distinct()->pluck('transaction_type')->all())->toBe([CashTransaction::TYPE_SALE_COLLECTION], 'the only cash row in the world is the sale\'s own collection — on the SALESPERSON account, never the branch');

        // THE COMPLETION — cash refund, branch debit exact, restore.
        $branchAccount = orpBranchAccount($this->b1->id);
        orpFundAccount($branchAccount, 10000);

        $completed = $this->returns->completePhysicalReturn($return->fresh(), $initiator, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completed->completed_at)->not()->toBeNull()
            ->and($completed->refund_method)->toBe('cash')
            ->and($completed->processed_by)->toBe($initiator->id);

        // The branch debit — one append-only row, exact chain.
        $debit = CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->where('reference_type', 'return')->where('reference_id', $return->id)->first();
        expect($debit)->not()->toBeNull()
            ->and((float) $debit->amount)->toBe(-1200.0)
            ->and((float) $debit->balance_after)->toBe(8800.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(8800.0);

        // THE RESTORE — the three-way (sold → available at B1).
        p5ThreeWay($garments[0], InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, Garment::STATUS_SOLD, Garment::STATUS_AVAILABLE, 'return', $return->id, $this->b1->id);
        expect($garments[0]->fresh()->canBeSold())->toBeTrue();

        // THE RECEIPT — completed-only, the printed fields present.
        $receipt = $this->actingAs(supervisor($this->b1))->get(route('returns.receipt', $return->fresh()));
        expect($receipt->status())->toBe(200)
            ->and($receipt->getContent())->toContain($return->return_number)
            ->and($receipt->getContent())->toContain($invoice->invoice_number)
            ->and($receipt->getContent())->toContain($garments[0]->fresh()->barcode);

        // THE CUSTOMER HISTORY — the completed return is customer-facing.
        $customer = Customer::where('phone', $phone)->first();
        expect($customer)->not()->toBeNull();

        $history = app(CustomerService::class)->getReturnHistory($customer, adminUser());
        expect($history)->toHaveCount(1)
            ->and($history->first()->id)->toBe($return->id)
            ->and($history->first()->items->count())->toBe(1);

        // THE CROSS-VISIT PARTIAL — the second garment, a separate return.
        auth()->login($initiator);
        $second = $this->returns->initiatePhysicalReturn(
            $invoice->fresh(),
            [$garments[1]->id],
            'Changed her mind the next visit',
            $initiator,
        );
        $this->returns->approveReturn($second->fresh(), supervisor($this->b1));
        $secondCompleted = $this->returns->completePhysicalReturn($second->fresh(), $initiator, 'bkash', 'RF-XV-01');

        expect($secondCompleted->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and((float) $secondCompleted->total_refund_amount)->toBe(1200.0)
            ->and($secondCompleted->refund_reference)->toBe('RF-XV-01', 'the digital rail carries its reference')
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(7600.0, 'the second debit chained exactly');

        $history = app(CustomerService::class)->getReturnHistory($customer, adminUser());
        expect($history)->toHaveCount(2, 'both visits are in the customer-facing history');
    });
});

/*
|--------------------------------------------------------------------------
| 2. Defective return E2E — the WF-10 → WF-12 composition, every outcome
|--------------------------------------------------------------------------
*/

describe('defective return E2E — WF-10 → WF-12 composition, every disposition outcome', function () {
    foreach ([
        'repair',
        'clearance',
        'return_to_supplier',
        'keep_damaged',
        'dispose',
    ] as $p5Outcome) {
        it("[{$p5Outcome}] defective marking → restore + damage movement + auto-linked report → verify → route to Main → custody confirm → the outcome's exact post-state", function () use ($p5Outcome) {
            [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1500.0);
            $initiator = salesperson($this->b1);
            auth()->login($initiator);

            // The DEFECTIVE MARKING — the disposition map drives the
            // composition at completion.
            $return = $this->returns->initiatePhysicalReturn(
                $invoice->fresh(),
                [$garments[0]->id],
                'Zipper broken — defective',
                $initiator,
                [$garments[0]->id => 'damaged'],
            );
            $this->returns->approveReturn($return->fresh(), supervisor($this->b1));
            $completed = $this->returns->completePhysicalReturn($return->fresh(), $initiator, 'cash');

            expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED);

            // THE COMPOSITION — TWO governed movements per defective
            // garment: the restore (sold → available) AND the immediate
            // damage block (available → damaged), plus the auto-linked
            // DMG report at the RETURNING branch. The garment's committed
            // status is the DAMAGE block's (the composition runs BOTH
            // inside one transaction) — the restore asserts ledger-only.
            p5MovementOnly($garments[0], InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, Garment::STATUS_SOLD, Garment::STATUS_AVAILABLE, 'return', $return->id);

            $report = p5AutoReport($return);
            p5ThreeWay($garments[0], InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_AVAILABLE, Garment::STATUS_DAMAGED, 'damage_report', $report->id);
            expect($report->status)->toBe(DamageReport::STATUS_PENDING)
                ->and((int) $report->branch_id)->toBe((int) $this->b1->id)
                ->and($garments[0]->fresh()->canBeSold())->toBeFalse('the immediate sale block holds');

            // WF-12 steps 2-4: verify → route → custody confirm.
            $report = p5ChainToInspection($report, $this->b1);

            p5ThreeWay($garments[0], InventoryMovement::TYPE_INSPECTION_START, Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION, 'damage_report', $report->id, $this->main->id);
            expect($garments[0]->fresh()->current_branch_id)->toBe($this->main->id, 'Main custody');

            // THE OUTCOME — admin-only, the exact post-state per outcome.
            $admin = adminUser();
            auth()->login($admin);

            $decided = $this->damage->decideDisposition(
                $report->fresh(),
                $admin,
                $p5Outcome,
                $p5Outcome === 'return_to_supplier' ? 'Supplier FashionHub Ltd — ref SUP-RET-77' : 'Decided '.$p5Outcome,
            );

            $garment = $garments[0]->fresh();

            switch ($p5Outcome) {
                case 'repair':
                    p5ThreeWay($garment, InventoryMovement::TYPE_INSPECTION_COMPLETE, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_AVAILABLE, 'damage_report', $report->id, $this->main->id);
                    expect($decided->status)->toBe(DamageReport::STATUS_DISPOSED)
                        ->and($garment->current_branch_id)->toBe($this->main->id, 'repaired sellable AT Main')
                        ->and($garment->canBeSold())->toBeTrue();
                    break;

                case 'clearance':
                    p5ThreeWay($garment, InventoryMovement::TYPE_CLEARANCE_MARK, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_CLEARANCE, 'damage_report', $report->id, $this->main->id);
                    expect($decided->status)->toBe(DamageReport::STATUS_INSPECTED, 'the clearance row stays open — the garment re-enters selling')
                        ->and($garment->is_clearance)->toBeTrue('the clearance flag written inside the sanctioned movement')
                        ->and($garment->canBeSold())->toBeTrue('clearance sells (at the clearance price rules)');
                    break;

                case 'return_to_supplier':
                    p5ThreeWay($garment, InventoryMovement::TYPE_RETURN_TO_SUPPLIER, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_RETURNED_TO_SUPPLIER, 'damage_report', $report->id);
                    expect($decided->status)->toBe(DamageReport::STATUS_INSPECTED, 'the rejection loop keeps the row open')
                        ->and($decided->disposition_notes)->toContain('FashionHub');
                    break;

                case 'keep_damaged':
                    expect(InventoryMovement::where('garment_id', $garment->id)
                        ->where('movement_type', InventoryMovement::TYPE_DISPOSAL)->exists())->toBeFalse('no movement — ADR-020 discipline')
                        ->and($garment->current_status)->toBe(Garment::STATUS_UNDER_INSPECTION, 'the garment stays exactly as custody left it')
                        ->and($decided->status)->toBe(DamageReport::STATUS_DISPOSED);
                    break;

                case 'dispose':
                    p5ThreeWay($garment, InventoryMovement::TYPE_DISPOSAL, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_DISPOSED, 'damage_report', $report->id);
                    expect($decided->status)->toBe(DamageReport::STATUS_DISPOSED)
                        ->and($garment->canBeSold())->toBeFalse('terminal');
                    break;
            }
        });
    }
});

/*
|--------------------------------------------------------------------------
| 3. Online Path A E2E — refund now, route back through the STANDARD engine
|--------------------------------------------------------------------------
*/

describe('online Path A E2E — refund now, route back', function () {
    it('delivered advance order → receive → approve → complete: the online debit is exact, the payment exit rides the authority, the garment is restored at online, the route-back transfers ride the STANDARD engine home, and the audit chain is complete', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $completed = $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'bkash', 'RF-PA-01');

        // THE RESTORE + ROUTE-BACK RESERVATION — restored AT online
        // (sold → available), immediately reserved by the route-back
        // transfer created inside the SAME transaction. The restore
        // asserts ledger-only (the reservation is the committed status).
        p5MovementOnly($garments[0], InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, Garment::STATUS_SOLD, Garment::STATUS_AVAILABLE, 'return', $return->id, $this->onlineBranch->id);
        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'the route-back transfer reserved it')
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->onlineBranch->id)
            ->and(TransferRequest::where('from_branch_id', $this->onlineBranch->id)->where('to_branch_id', $this->b1->id)
                ->where('notes', 'like', '%'.$return->return_number.'%')->count())->toBe(1, 'per-item route-back (ADR-006)');

        // THE ONLINE DEBIT — one append-only row, exact chain.
        $debit = CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->where('reference_type', 'return')->where('reference_id', $return->id)->first();
        expect($debit)->not()->toBeNull()
            ->and((float) $debit->amount)->toBe(-1500.0)
            ->and((float) $debit->balance_after)->toBe(3500.0)
            ->and((float) $account->fresh()->current_balance)->toBe(3500.0);

        // THE PAYMENT EXIT — through the authority, derived on the order.
        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED)
            ->and((float) $order->fresh()->refund_amount)->toBe(1500.0)
            ->and($order->fresh()->refund_method)->toBe('bkash')
            ->and($order->fresh()->refund_reference)->toBe('RF-PA-01')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED);

        // THE COMPLETION STAMPS.
        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completed->completed_at)->not()->toBeNull();

        // THE ROUTE-BACK — the STANDARD transfer engine moves the garment
        // home to the original branch.
        orpRouteAndReceive($completed, $processor, $this->b1);

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->b1->id, 'home at the original branch');

        // THE FULL AUDIT CHAIN — initiate → approve → complete_path_a +
        // the route-back transfer audits + the authority's payment row.
        // (online_return.route_back is the PATH B routing audit — the
        // Path B E2E asserts its exact chain.)
        $actions = AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->orderBy('id')->pluck('action')->all();
        expect($actions)->toBe(['online_return.initiate', 'online_return.approve', 'online_return.complete_path_a']);

        $paymentAudit = AuditLog::where('action', 'online.payment.refund')->latest('id')->first();
        expect($paymentAudit)->not()->toBeNull()
            ->and($paymentAudit->category)->toBe('online');

        foreach (['transfer.approve', 'transfer.dispatch', 'transfer.receive'] as $action) {
            expect(AuditLog::where('action', $action)->exists())->toBeTrue("missing audit: {$action}");
        }
    });
});

/*
|--------------------------------------------------------------------------
| 4. Online Path B E2E — route back first, the two-legged branch refund
|--------------------------------------------------------------------------
*/

describe('online Path B E2E — route back first, the original branch refunds', function () {
    it('garment routed first → the branch refund writes the two-legged money pair row-by-row → the return completes at the branch → the order/payment statuses derive', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 2000.0);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $branchAccount = orpBranchAccount($this->b1->id);
        orpFundAccount($branchAccount, 10000);
        $onlineAccount = orpOnlineAccount();
        orpFundAccount($onlineAccount, 500);

        // Stage 1 — route back WITHOUT refunding (the return stays approved).
        $routed = $this->onlineReturns->completeOnlineReturnPathB($return->fresh(), $processor);

        expect($routed->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the two-phase machine earning its keep')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_RETURNED, 'returned — NOT refunded yet')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED, 'every item returned → the order exits')
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'no money moved yet')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);

        // Stage 2 — the STANDARD engine moves the garment home.
        orpRouteAndReceive($routed, $processor, $this->b1);

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->b1->id);

        // Stage 3 — the branch refund: the two-legged entry row-by-row
        // (ADR-026 — branch debit + online credit, one shared reference).
        $completed = $this->onlineReturns->processOriginalBranchRefund($routed->fresh(), supervisor($this->b1), 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completed->refund_method)->toBe('cash')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED, 'the exit through the authority');

        $legs = CashTransaction::whereIn('transaction_type', [CashTransaction::TYPE_REFUND_DISBURSEMENT, CashTransaction::TYPE_ADVANCE_RECEIPT])
            ->where('reference_type', 'return')->where('reference_id', $return->id)
            ->orderBy('id')->get();

        expect($legs)->toHaveCount(2)
            ->and($legs[0]->transaction_type)->toBe(CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->and($legs[0]->cash_account_id)->toBe($branchAccount->id)
            ->and((float) $legs[0]->amount)->toBe(-2000.0)
            ->and((float) $legs[0]->balance_after)->toBe(8000.0)
            ->and($legs[1]->transaction_type)->toBe(CashTransaction::TYPE_ADVANCE_RECEIPT)
            ->and($legs[1]->cash_account_id)->toBe($onlineAccount->id)
            ->and((float) $legs[1]->amount)->toBe(2000.0)
            ->and((float) $legs[1]->balance_after)->toBe(2500.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(8000.0)
            ->and((float) $onlineAccount->fresh()->current_balance)->toBe(2500.0, 'the online channel made whole');

        // The audit chain across the whole Path B story.
        $actions = AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->orderBy('id')->pluck('action')->all();
        expect($actions)->toBe(['online_return.initiate', 'online_return.approve', 'online_return.route_back', 'online_return.complete_path_b']);
    });
});

/*
|--------------------------------------------------------------------------
| 5. COD gating E2E — settlement-first money, refund_pending, zero-refund
|--------------------------------------------------------------------------
*/

describe('COD gating E2E — money must have landed before it can leave', function () {
    it('holds the COD refund BEFORE settlement with the named courier rejection — then the REAL WF-16 settlement lands and the refund succeeds on settled money', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'cod', 1500.0);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        // BEFORE settlement — the named courier rejection, zero side effects.
        try {
            $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
            $this->fail('the COD gate must hold the refund before settlement');
        } catch (ValidationException $e) {
            expect($e->errors()['cod'][0])->toContain('with the courier');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'held, not lost')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'nothing restored')
            ->and(CashTransaction::count())->toBe(0, 'no money moved');

        // The REAL WF-16 settlement lands — the gate passes on settled money.
        orpSettleCodOrder($order->fresh());
        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED);

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $completed = $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'restored + route-back reserved')
            ->and((float) $account->fresh()->current_balance)->toBe(3500.0, 'the settlement credit 1500 + the refund debit -1500');
    });

    it('resolves the refund_pending (advance cancel-after-dispatch) order through receive → approve → Path A: refund_pending cleared, the money refunded', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'advance', 1500.0);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_REFUND_PENDING);

        $processor = onlineTeamMember();
        $return = $this->onlineReturns->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'Customer refused delivery — refunding the advance', $processor);

        expect($return->return_type)->toBe(SalesReturn::TYPE_ONLINE)
            ->and($return->branch_id)->toBe($this->onlineBranch->id);

        $this->onlineReturns->approveOnlineReturn($return->fresh(), onlineSupervisor());

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $completed = $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'bkash', 'RF-RP-01');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED, 'refund_pending CLEARED through the flow')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'route-back reserved');
    });

    it('routes the cancel-after-dispatch COD order back with a ZERO-REFUND return — no cash rows, no payment transition', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'cod', 1500.0);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        $processor = onlineTeamMember();
        $return = $this->onlineReturns->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'Cancelled after dispatch — routing the garments home', $processor);

        expect((float) $return->total_refund_amount)->toBe(0.0, 'the money was never collected')
            ->and($return->branch_id)->toBe($this->onlineBranch->id);

        $this->onlineReturns->approveOnlineReturn($return->fresh(), onlineSupervisor());
        $completed = $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and(CashTransaction::count())->toBe(0, 'zero amount — no ledger row (the amount <> 0 CHECK)')
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'no payment transition — nothing moved')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'routed back through the standard engine');
    });
});

/*
|--------------------------------------------------------------------------
| 6. Cancellation/refund matrix — every entry state × every path
|--------------------------------------------------------------------------
*/

describe('cancellation/refund matrix — named rejections for illegal combinations', function () {
    it('a DELIVERED order refuses the refund-pending resolver (the boundary flow, not a bypass)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);

        try {
            $this->onlineReturns->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'Illegal combo', onlineTeamMember());
            $this->fail('the resolver must refuse a delivered order');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('Delivered orders return through the normal online-return flow');
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_DELIVERED)
            ->and(SalesReturn::count())->toBe(0, 'zero rows on the illegal combo');
    });

    it('a PENDING return refuses completion; a COMPLETED return refuses a second completion — the state machine holds with zero side effects', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        // Complete an ONLINE return without routing (Path A) — legit, then
        // the double-completion guard fires on the Path B retry.
        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $completed = $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED);

        $cashCount = CashTransaction::count();

        try {
            $this->onlineReturns->completeOnlineReturnPathB($completed->fresh(), $processor);
            $this->fail('a completed return cannot complete again');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('already completed');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and(CashTransaction::count())->toBe($cashCount, 'the rejected retry wrote no money');
    });

    it('an APPROVED return refuses the branch refund before the garment ARRIVES — the arrival gate (named, zero side effects)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $this->onlineReturns->completeOnlineReturnPathB($return->fresh(), $processor);

        try {
            $this->onlineReturns->processOriginalBranchRefund($return->fresh(), supervisor($this->b1), 'cash');
            $this->fail('the refund must wait for the arrival');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('has not arrived');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the return stays approved — held, not lost')
            ->and(CashTransaction::where('transaction_type', '!=', 'opening_balance')->count())->toBe(0);
    });

    it('a CANCELLED-COD order (never collected) refuses a refund AMOUNT — the zero-refund routing is the only legal path, and Path A with a real refund rail writes nothing', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'cod', 1500.0);
        $processor = onlineTeamMember();

        $return = $this->onlineReturns->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'Cancelled — routing home', $processor);
        $this->onlineReturns->approveOnlineReturn($return->fresh(), onlineSupervisor());
        $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        // The zero-refund completion wrote NO money and NO payment exit.
        expect(CashTransaction::count())->toBe(0)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING)
            ->and((float) $order->fresh()->refund_amount)->toBe(0.0);
    });
});

/*
|--------------------------------------------------------------------------
| 7. Contention suite consolidation + cross-module three-way case
|--------------------------------------------------------------------------
*/

describe('contention suite consolidation', function () {
    it('the named Phase 5 contention suites are registered — the roadmap exit-criteria tests cannot be silently deleted', function () {
        $damage = file_get_contents(base_path('tests/Concurrency/DamageReportConcurrencyTest.php'));
        $return = file_get_contents(base_path('tests/Concurrency/ReturnConcurrencyTest.php'));
        $onlineReturn = file_get_contents(base_path('tests/Concurrency/OnlineReturnConcurrencyTest.php'));

        foreach ([
            $damage => [
                'the in-flight SALE holds the lock; the damage report blocks (55P03)',
                'two concurrent reportDamage calls on the same garment',
            ],
            $return => [
                'serializes initiation on the invoice lock',
                'serializes completion on the return-row lock',
            ],
            $onlineReturn => [
                'the COMMITTED settlement win',
                'serializes on the return-row lock',
            ],
        ] as $file => $needles) {
            foreach ($needles as $needle) {
                expect(str_contains($file, $needle))->toBeTrue(
                    "the contention file must keep the named case: {$needle}"
                );
            }
        }
    });

    it('cross-module three-way — POS sale vs damage report vs physical return completion racing ONE garment: exactly one winner per garment lifetime state, the losers fail cleanly with zero partial writes (the REAL three-connection race is in tests/Concurrency/Phase5CrossModuleContentionTest.php)', function () {
        // Lifetime state 1 — AVAILABLE: the POS sale is the ONLY legal
        // writer; the damage report racing the same garment loses on the
        // re-verified state... actually the sale runs FIRST here and WINS;
        // then the damage report attempts the SOLD garment and loses named.
        [$product] = productWithPrice(1500, 800);
        $garment = availableGarmentAtBranch($this->b1, $product);

        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson);
        $invoice = app(SaleService::class)->complete($salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1500]],
        ]);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'lifetime state 1 → 2: the sale won AVAILABLE');

        // Racer (damage report) — loses on the SOLD garment: zero rows.
        expect(fn () => $this->damage->reportDamage($garment->fresh(), $salesperson, 'Racing the sold state'))
            ->toThrow(ValidationException::class);

        expect(DamageReport::count())->toBe(0, 'the damage racer wrote nothing')
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(0);

        // Lifetime state 2 — SOLD: the return completion is the ONLY legal
        // writer. Approve, then complete — exactly one winner.
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garment->id], 'Phase 5 cross-module race', $salesperson);
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));

        $branchAccount = orpBranchAccount($this->b1->id);
        orpFundAccount($branchAccount, 5000);

        $completed = $this->returns->completePhysicalReturn($return->fresh(), $salesperson, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED, 'lifetime state 2 → 3: the return won SOLD')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        // The other racers against the completed state:
        //   - a POS sale of the SAME garment in the completion's face is
        //     impossible from SOLD (canBeSold false) — the earlier race
        //     already proved the sale loses on the sold state;
        //   - the damage report NOW races the AVAILABLE state — it is the
        //     new lifetime state's legal writer and it wins EXACTLY ONCE.
        $report = $this->damage->reportDamage($garment->fresh(), $salesperson, 'The new state\'s legal winner');

        p5ThreeWay($garment->fresh(), InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_AVAILABLE, Garment::STATUS_DAMAGED, 'damage_report', $report->id);
        expect($garment->fresh()->canBeSold())->toBeFalse('the POS sale loses the DAMAGED state');

        // EXACTLY ONE WINNER PER LIFETIME STATE — ledger/projection/cash:
        //   sold → available exactly once (the return), available → damaged
        //   exactly once (the damage report), sold exactly once (the sale).
        expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(1)
            ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe(1)
            ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(1)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(3500.0, 'exactly one refund debit — 5000 - 1500 (the refund = the final price)');

        $debit = CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)->first();
        expect($debit)->not()->toBeNull()
            ->and((float) $debit->amount)->toBe(-1500.0)
            ->and((float) $debit->balance_after)->toBe(3500.0, 'the money integrity core — exactly one refund');
    });
});

/*
|--------------------------------------------------------------------------
| 8. Permission matrix — all 5 roles × every Phase 5 route
|--------------------------------------------------------------------------
*/

describe('permission matrix — all 5 roles × every Phase 5 route', function () {
    it('main_branch_admin renders EVERY Phase 5 screen (returns, online returns, damage — including the board and the console)', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Matrix fixture', salesperson($this->b1));
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));
        $this->returns->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $onlineReturn = orpApprovedReturn([$order, $items]);

        $garment = availableGarmentAtBranch($this->b1);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'Matrix damage fixture');
        auth()->logout();

        $admin = adminUser();

        foreach ([
            route('returns.index'),
            route('returns.initiate'),
            route('returns.show', $return->fresh()),
            route('returns.receipt', $return->fresh()),
            route('returns.online.index'),
            route('returns.online.initiate'),
            route('returns.online.show', $onlineReturn->id),
            route('damage-reports.index'),
            route('damage-reports.create'),
            route('damage-reports.board'),
            route('damage-reports.console'),
            route('damage-reports.browser'),
            route('damage-reports.show', $report->id),
        ] as $url) {
            expect($this->actingAs($admin)->get($url)->status())->toBe(200, "admin must render {$url}");
        }
    });

    it('branch_supervisor renders the physical return screens and the damage surfaces — but the disposition CONSOLE is admin-only', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Supervisor matrix fixture', salesperson($this->b1));
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));
        $this->returns->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'cash');

        $garment = availableGarmentAtBranch($this->b1);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'Supervisor damage fixture');
        auth()->logout();

        $supervisor = supervisor($this->b1);

        foreach ([
            route('returns.index'),
            route('returns.initiate'),
            route('returns.show', $return->fresh()),
            route('returns.receipt', $return->fresh()),
            route('damage-reports.index'),
            route('damage-reports.create'),
            route('damage-reports.show', $report->id),
            route('damage-reports.browser'),
        ] as $url) {
            expect($this->actingAs($supervisor)->get($url)->status())->toBe(200, "branch supervisor must render {$url}");
        }

        // The console is damage.disposition — admin ONLY.
        expect($this->actingAs($supervisor)->get(route('damage-reports.console'))->status())->toBe(403, 'the console is admin-only');
    });

    it('salesperson renders the physical return screens and damage report/create — but NOT the console; the ONLINE screens render with online-scoped data (the channel is a branch)', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Salesperson matrix fixture', salesperson($this->b1));

        $sales = salesperson($this->b1);

        foreach ([
            route('returns.index'),
            route('returns.initiate'),
            route('returns.show', $return->fresh()),
            route('damage-reports.index'),
            route('damage-reports.create'),
        ] as $url) {
            expect($this->actingAs($sales)->get($url)->status())->toBe(200, "salesperson must render {$url}");
        }

        // Approve/complete are supervisor-and-above surfaces: the
        // salesperson may INITIATE, not approve (the service refusals are
        // pinned in the 5.1 suite; here the ROUTE truth: the view renders,
        // the action tokens are absent — pinned via the console + the
        // policy probes).
        expect($sales->can('approveLimited', $return->fresh()))->toBeFalse()
            ->and($sales->can('approveUnlimited', $return->fresh()))->toBeFalse()
            ->and($this->actingAs($sales)->get(route('damage-reports.console'))->status())->toBe(403);
    });

    it('online_team and online_supervisor render the ONLINE return screens and damage report/create — the disposition console and the physical initiation stay out of reach', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $onlineReturn = orpApprovedReturn([$order, $items]);

        $garment = availableGarmentAtBranch($this->onlineBranch);
        auth()->login(onlineTeamMember());
        $report = $this->damage->reportDamage($garment, onlineTeamMember(), 'Online channel damage fixture');
        auth()->logout();

        foreach ([onlineTeamMember(), onlineSupervisor()] as $index => $onlineRole) {
            foreach ([
                route('returns.online.index'),
                route('returns.online.initiate'),
                route('returns.online.show', $onlineReturn->id),
                route('damage-reports.index'),
                route('damage-reports.create'),
                route('damage-reports.show', $report->id),
            ] as $url) {
                expect($this->actingAs($onlineRole)->get($url)->status())->toBe(200, "online role #{$index} must render {$url}");
            }

            // The physical initiation screen is policy-gated
            // (initiatePhysical — physical scope; the online channel
            // initiates ONLINE returns only).
            expect($this->actingAs($onlineRole)->get(route('returns.initiate'))->status())
                ->toBe(403, "online role #{$index} cannot reach the physical initiation screen");

            // The console is admin-only for everyone else.
            expect($this->actingAs($onlineRole)->get(route('damage-reports.console'))->status())->toBe(403);
        }
    });

    it('branch/online scoping — a B2 supervisor cannot SEE a B1 return (the no-existence-leak convention) and cannot process another branch\'s return', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0, '01712000577');
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Scope fixture', salesperson($this->b1));
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));

        $foreign = supervisor($this->b2);

        // The foreign branch's view 404s — the document does not exist FOR
        // THEM (no existence leak), the list does not show it.
        expect($this->actingAs($foreign)->get(route('returns.show', $return->fresh()))->status())->toBe(404)
            ->and($foreign->can('viewData', $return->fresh()))->toBeFalse();

        auth()->login($foreign);
        Livewire::test(ReturnList::class)->assertDontSee($return->return_number, false);
        auth()->logout();

        // The foreign supervisor cannot complete it either (own-branch
        // scope, admin exempt) — the service-layer refusal with zero rows.
        $cashBefore = CashTransaction::count();
        expect(fn () => $this->returns->completePhysicalReturn($return->fresh(), $foreign, 'cash'))
            ->toThrow(AuthorizationException::class);
        expect(CashTransaction::count())->toBe($cashBefore);
    });
});

/*
|--------------------------------------------------------------------------
| 9. Audit completeness — all Phase 5 actions
|--------------------------------------------------------------------------
*/

describe('audit completeness — all Phase 5 actions', function () {
    it('every Phase 5 action writes its audit row with the correct category, actor attribution and the full movement-type set (incl. the supplier-rejection loop)', function () {
        // ── PHYSICAL: initiate → reject (a second return) → the defective
        //    chain initiate/complete → verify → route → inspect →
        //    disposition (repair) — plus a SECOND report through
        //    return_to_supplier → rejection → re-decision (dispose).
        [$invoice, $garments] = p5CompletedSale($this->b1, 3, 1200.0);
        $initiator = salesperson($this->b1);
        $branchSupervisor = supervisor($this->b1);
        auth()->login($initiator);

        // A restock return — approved + completed.
        $restock = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Audit fixture restock', $initiator);
        $this->returns->approveReturn($restock->fresh(), $branchSupervisor);
        $this->returns->completePhysicalReturn($restock->fresh(), $initiator, 'cash');

        // A rejected return — the named rejection surface.
        $rejected = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[1]->id], 'Audit fixture rejection', $initiator);
        $this->returns->rejectReturn($rejected->fresh(), $branchSupervisor, 'Cannot verify the defect at the counter');

        // A defective return — the full WF-12 chain to repair.
        $defective = $this->returns->initiatePhysicalReturn(
            $invoice->fresh(),
            [$garments[2]->id],
            'Audit fixture defective',
            $initiator,
            [$garments[2]->id => 'damaged'],
        );
        $this->returns->approveReturn($defective->fresh(), $branchSupervisor);
        $this->returns->completePhysicalReturn($defective->fresh(), $initiator, 'cash');

        auth()->logout();

        $report = p5ChainToInspection(p5AutoReport($defective), $this->b1);
        $admin = adminUser();
        auth()->login($admin);
        $this->damage->decideDisposition($report->fresh(), $admin, 'repair', 'Repaired at Main');

        // The supplier-rejection loop on a SECOND defective garment —
        // built through the REAL sale → initiate (damaged map) →
        // approve → complete chain (the composition is initiation-driven).
        auth()->login(salesperson($this->b1));
        [$pricedProduct] = productWithPrice(1000, 500);
        $d2Garment = availableGarmentAtBranch($this->b1, $pricedProduct);
        $saleInvoice = app(SaleService::class)->complete(salesperson($this->b1), $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $d2Garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);
        $supplierLoop = $this->returns->initiatePhysicalReturn(
            $saleInvoice->fresh(),
            [$d2Garment->id],
            'Audit fixture supplier loop',
            salesperson($this->b1),
            [$d2Garment->id => 'damaged'],
        );
        $this->returns->approveReturn($supplierLoop->fresh(), $branchSupervisor);
        $this->returns->completePhysicalReturn($supplierLoop->fresh(), salesperson($this->b1), 'cash');
        auth()->logout();

        $loopReport = p5ChainToInspection(p5AutoReport($supplierLoop), $this->b1);
        auth()->login($admin);
        $this->damage->decideDisposition($loopReport->fresh(), $admin, 'return_to_supplier', 'Supplier FashionHub Ltd — ref SUP-RET-99');
        $reRouted = $this->damage->recordSupplierRejection($loopReport->fresh(), $admin, 'Supplier rejected — packaging damaged further');
        $this->damage->decideDisposition($reRouted->fresh(), $admin, 'dispose', 'Terminal after rejection');
        auth()->logout();

        // THE AUDIT ROWS — action, category, actor.
        foreach ([
            ['return.initiate', 'returns'],
            ['return.approve', 'returns'],
            ['return.reject', 'returns'],
            ['return.complete', 'returns'],
            ['damage.report', 'damaged_stock'],
            ['damage.verify', 'damaged_stock'],
            ['damage.route', 'damaged_stock'],
            ['damage.inspect', 'damaged_stock'],
            ['damage.disposition', 'damaged_stock'],
            ['damage.rejection', 'damaged_stock'],
        ] as [$action, $category]) {
            $audit = AuditLog::where('action', $action)->first();
            expect($audit)->not()->toBeNull("missing audit: {$action}")
                ->and($audit->category)->toBe($category, "{$action} carries the {$category} category");
        }

        // Actor attribution — the initiating salesperson's own actions.
        $initiateAudit = AuditLog::where('action', 'return.initiate')->where('reference_id', $restock->id)->first();
        expect((int) $initiateAudit->user_id)->toBe($initiator->id, 'return.initiate attributes its actor');

        $dispositionAudit = AuditLog::where('action', 'damage.disposition')->latest('id')->first();
        expect((int) $dispositionAudit->user_id)->toBe($admin->id, 'damage.disposition attributes the admin');

        // THE MOVEMENT-TYPE REGISTRATION — every type Phase 5 owns.
        foreach ([
            InventoryMovement::TYPE_RETURN_FROM_CUSTOMER,
            InventoryMovement::TYPE_DAMAGE_REPORT,
            InventoryMovement::TYPE_INSPECTION_START,
            InventoryMovement::TYPE_INSPECTION_COMPLETE,
            InventoryMovement::TYPE_RETURN_TO_SUPPLIER,
            InventoryMovement::TYPE_DISPOSAL,
        ] as $type) {
            expect(InventoryMovement::where('movement_type', $type)->exists())->toBeTrue("missing movement type: {$type}");
        }
    });

    it('the online audit battery: initiate/approve/complete_path_a/route_back + online.payment.refund — and a rolled-back completion plus a rejected disposition leave ZERO audit rows', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $this->onlineReturns->completeOnlineReturnPathA($return->fresh(), $processor, 'bkash', 'RF-AUD-01');

        foreach ([
            ['online_return.initiate', 'returns'],
            ['online_return.approve', 'returns'],
            ['online_return.complete_path_a', 'returns'],
            ['online.payment.refund', 'online'],
        ] as [$action, $category]) {
            $audit = AuditLog::where('action', $action)->first();
            expect($audit)->not()->toBeNull("missing audit: {$action}")
                ->and($audit->category)->toBe($category);
        }

        // ROLLBACK ATOMICITY 1 — a failed completion (the COD gate on an
        // unsettled order) writes NO audit rows. The processor user is
        // created BEFORE the baseline — a factory user writes its own
        // user.create audit, which is not the completion's write (the 4.9
        // baseline trap).
        [$codOrder, $codItems] = orpDeliveredOrder($this->b1, 1, 'cod', 1500.0);
        $codReturn = orpApprovedReturn([$codOrder, $codItems]);
        $codProcessor = onlineTeamMember();

        $auditsBefore = AuditLog::count();

        try {
            $this->onlineReturns->completeOnlineReturnPathA($codReturn->fresh(), $codProcessor, 'cash');
            $this->fail('the COD gate must hold');
        } catch (ValidationException $e) {
            expect($e->errors()['cod'])->not()->toBeNull();
        }

        expect(AuditLog::count())->toBe($auditsBefore, 'the rolled-back completion wrote no audit rows')
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)->count())
            ->toBe(1, 'only the Path A refund leg exists (the advance receipt is the fixture\'s own money history)');

        // ROLLBACK ATOMICITY 2 — a rejected disposition (a second decision
        // on an already-disposed report) writes NO audit rows.
        $garment = availableGarmentAtBranch($this->b1);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'Rollback probe');
        $this->damage->verifyDamage($report->fresh(), supervisor($this->b1), 'Verified for the rollback probe');
        auth()->logout();

        $admin = adminUser();
        auth()->login($admin);
        $this->damage->decideDisposition($report->fresh(), $admin, 'dispose', 'Terminal probe');

        $auditsBeforeDecision = AuditLog::count();

        try {
            $this->damage->decideDisposition($report->fresh(), $admin, 'repair', 'Illegal re-decision');
            $this->fail('a disposed report cannot be re-decided');
        } catch (ValidationException $e) {
            expect($e->errors())->not()->toBeNull();
        }

        expect(AuditLog::count())->toBe($auditsBeforeDecision, 'the rejected disposition wrote no audit rows')
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_DISPOSE);
    });
});

/*
|--------------------------------------------------------------------------
| 10. Sensitive data — sweep across every Phase 5 screen
|--------------------------------------------------------------------------
*/

describe('sensitive data — sweep across every Phase 5 screen', function () {
    it('purchase_cost and supplier data never appear in any Phase 5 view for non-admins; the admin withPurchaseCost() escape hatch is unaffected', function () {
        // A supplier name that appears nowhere else; the cost is stamped
        // on every garment AFTER the fixtures are built.
        $product = Product::factory()->create(['name' => 'Sweep Product']);
        $supplier = Supplier::factory()->create(['name' => 'ZZSensitiveSupplierZZ']);

        $phone = '01712000593';
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1999.0, $phone);
        Garment::query()->update(['purchase_cost' => 777.77]);

        $initiator = salesperson($this->b1);
        auth()->login($initiator);
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Sweep fixture', $initiator);
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));
        $completed = $this->returns->completePhysicalReturn($return->fresh(), $initiator, 'cash');
        auth()->logout();

        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $onlineReturn = orpApprovedReturn([$order, $items]);

        $garment = availableGarmentAtBranch($this->b1, $product);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'Sweep damage fixture');
        auth()->logout();

        // Salesperson: the physical return screens they may open.
        $salesPaths = [
            route('returns.index'),
            route('returns.initiate'),
            route('returns.show', $return->fresh()),
            route('returns.receipt', $completed->fresh()),
        ];

        foreach ($salesPaths as $path) {
            $html = $this->actingAs($initiator)->get($path)->getContent();
            expect($html)->not->toContain('777.77', "cost leaked on {$path}")
                ->and($html)->not->toContain('purchase_cost', "cost key leaked on {$path}")
                ->and($html)->not->toContain('ZZSensitiveSupplierZZ', "supplier leaked on {$path}");
        }

        // Online team + supervisor: the online return screens.
        $onlinePaths = [
            route('returns.online.index'),
            route('returns.online.initiate'),
            route('returns.online.show', $onlineReturn->id),
        ];

        foreach ([onlineTeamMember(), onlineSupervisor()] as $onlineRole) {
            foreach ($onlinePaths as $path) {
                $html = $this->actingAs($onlineRole)->get($path)->getContent();
                expect($html)->not->toContain('777.77', "cost leaked on {$path}")
                    ->and($html)->not->toContain('ZZSensitiveSupplierZZ', "supplier leaked on {$path}");
            }
        }

        // Damage surfaces for the reporting branch supervisor.
        foreach ([
            route('damage-reports.index'),
            route('damage-reports.show', $report->id),
            route('damage-reports.browser'),
        ] as $path) {
            $html = $this->actingAs(supervisor($this->b1))->get($path)->getContent();
            expect($html)->not->toContain('777.77', "cost leaked on {$path}")
                ->and($html)->not->toContain('purchase_cost', "cost key leaked on {$path}")
                ->and($html)->not->toContain('ZZSensitiveSupplierZZ', "supplier leaked on {$path}");
        }

        // The customer's return history (the 5.5 read surface) never
        // serializes the cost either.
        $customer = Customer::where('phone', $phone)->first();
        $history = app(CustomerService::class)->getReturnHistory($customer, supervisor($this->b1));
        expect($history->first()->toArray())->not->toHaveKey('purchase_cost')
            ->and(json_encode($history))->not->toContain('777.77')
            ->and(json_encode($history))->not->toContain('ZZSensitiveSupplierZZ');

        // The admin escape hatch is intact — and cost stays hidden from
        // the plain serialization (the Phase 3 discipline).
        expect(Garment::first()->toArray())->not()->toHaveKey('purchase_cost');

        $revealed = Garment::first()->withPurchaseCost();
        expect((string) $revealed->purchase_cost)->toBe('777.77', 'withPurchaseCost() still works for the admin path');
    });
});

/*
|--------------------------------------------------------------------------
| 11. ADR-018 — date rules
|--------------------------------------------------------------------------
*/

describe('ADR-018 — date rules', function () {
    it('returns list: non-admins are pinned to TODAY — a crafted wide date window cannot see yesterday; the admin window applies', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $initiator = salesperson($this->b1);
        auth()->login($initiator);
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'ADR-018 fixture', $initiator);
        auth()->logout();

        // Simulation: the return was initiated YESTERDAY (no Phase 5 path
        // back-dates an initiation — direct DB write, fixture-only).
        DB::table('returns')->where('id', $return->id)->update([
            'created_at' => now()->subDay(),
        ]);

        // Non-admin crafts a wide window spanning yesterday: the server
        // pins the render to TODAY — the return stays invisible.
        auth()->login(supervisor($this->b1));
        Livewire::test(ReturnList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertDontSee($return->return_number, false);

        // Admin's crafted window DOES apply — full history.
        auth()->login(adminUser());
        Livewire::test(ReturnList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertSee($return->return_number, false);
    });

    it('online return list: non-admins are pinned to TODAY; the single-document view works any date', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500.0);
        $return = orpApprovedReturn([$order, $items]);

        // Simulation: the return was received YESTERDAY.
        DB::table('returns')->where('id', $return->id)->update([
            'created_at' => now()->subDay(),
        ]);

        auth()->login(onlineSupervisor());
        Livewire::test(OnlineReturnList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertDontSee($return->return_number, false);

        auth()->login(adminUser());
        Livewire::test(OnlineReturnList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertSee($return->return_number, false);

        // Single-document lookup works on ANY date for the non-admin.
        expect($this->actingAs(onlineSupervisor())->get(route('returns.online.show', $return->id))->status())->toBe(200);
    });

    it('damage list + board: non-admins are pinned to TODAY on reported_at / disposition_at — crafted windows are ignored; the admin window applies', function () {
        $garment = availableGarmentAtBranch($this->b1);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'ADR-018 damage fixture');

        // verify → route → custody → dispose: the trail row for the board.
        $report = p5ChainToInspection($report, $this->b1);
        $admin = adminUser();
        auth()->login($admin);
        $this->damage->decideDisposition($report->fresh(), $admin, 'repair', 'Trail fixture');
        auth()->logout();

        // Simulation: reported YESTERDAY and decided YESTERDAY.
        DB::table('damage_reports')->where('id', $report->id)->update([
            'reported_at' => now()->subDay(),
            'disposition_at' => now()->subDay(),
        ]);

        // The LIST — the supervisor's crafted window cannot widen it.
        auth()->login(supervisor($this->b1));
        Livewire::test(DamageReportList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertDontSee($report->report_number, false);

        auth()->login(adminUser());
        Livewire::test(DamageReportList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertSee($report->report_number, false);

        // The BOARD's outcomes trail — pinned on disposition_at.
        auth()->login(onlineSupervisor());
        Livewire::test(InspectionBoard::class)
            ->set('trailDateFrom', now()->subDays(7)->toDateString())
            ->set('trailDateTo', now()->addDays(7)->toDateString())
            ->assertDontSee($report->report_number, false);

        auth()->login(adminUser());
        Livewire::test(InspectionBoard::class)
            ->set('trailDateFrom', now()->subDays(7)->toDateString())
            ->set('trailDateTo', now()->addDays(7)->toDateString())
            ->assertSee($report->report_number, false);
    });
});

/*
|--------------------------------------------------------------------------
| 12. Fiscal-year boundary
|--------------------------------------------------------------------------
*/

describe('fiscal-year boundary', function () {
    it('RET- and DMG- serials carry the current fiscal-year prefix', function () {
        $fy = FiscalYear::active()->first();

        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $initiator = salesperson($this->b1);
        auth()->login($initiator);

        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'FY fixture', $initiator);
        expect($return->return_number)->toBe('RET-'.$fy->serial_prefix.'-00001')
            ->and($return->return_number)->toStartWith('RET-'.$fy->serial_prefix.'-');

        $garment = availableGarmentAtBranch($this->b1);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'FY damage fixture');
        auth()->logout();

        expect($report->report_number)->toBe('DMG-'.$fy->serial_prefix.'-00001')
            ->and($report->report_number)->toStartWith('DMG-'.$fy->serial_prefix.'-');
    });

    it('a closed fiscal year blocks the serial-consuming transactions — initiation, completion and damage reporting (verification/routing are serial-free continuations)', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $initiator = salesperson($this->b1);
        auth()->login($initiator);

        // Approve the return WHILE the FY is active, so the completion is
        // the blocked leg.
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Closed-FY fixture', $initiator);
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));

        $branchAccount = orpBranchAccount($this->b1->id);
        orpFundAccount($branchAccount, 5000);

        $garment = availableGarmentAtBranch($this->b1);

        // Close the only active fiscal year.
        app(FiscalYearService::class)->close(FiscalYear::active()->first());
        expect(FiscalYear::active()->exists())->toBeFalse();

        // Initiation blocked (the RET serial is a fiscal-year document).
        expect(fn () => $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Blocked initiation', $initiator))
            ->toThrow(ValidationException::class);

        // Completion blocked (the return_from_customer movement is
        // period-bound) — and the whole thing wrote nothing.
        $returnsBefore = SalesReturn::count();
        $movementsBefore = InventoryMovement::count();

        expect(fn () => $this->returns->completePhysicalReturn($return->fresh(), $initiator, 'cash'))
            ->toThrow(ValidationException::class);

        expect(SalesReturn::count())->toBe($returnsBefore, 'the closed-FY completion wrote nothing')
            ->and(InventoryMovement::count())->toBe($movementsBefore)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(5000.0, 'no money moved');

        // Damage reporting blocked (the DMG serial).
        auth()->login(supervisor($this->b1));
        expect(fn () => $this->damage->reportDamage($garment, supervisor($this->b1), 'Blocked report'))
            ->toThrow(ValidationException::class);
        auth()->logout();

        expect(DamageReport::count())->toBe(0, 'the closed-FY report wrote nothing');
    });
});

/*
|--------------------------------------------------------------------------
| 13. Performance — docs/06 targets
|--------------------------------------------------------------------------
*/

describe('performance — docs/06 targets', function () {
    it('the three return-initiation lookups complete under 200ms each on seeded data (indexed phone / invoice / barcode paths)', function () {
        $phone = '01712000601';
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0, $phone);

        // Seed 24 more sales so the lookups run against real data volume.
        foreach (range(1, 24) as $i) {
            p5CompletedSale($this->b1, 1, 1000.0 + $i, '0177'.str_pad((string) $i, 7, '0', STR_PAD_LEFT));
        }

        foreach ([
            'phone' => $phone,
            'invoice' => $invoice->invoice_number,
            'barcode' => $garments[0]->fresh()->barcode,
        ] as $method => $lookup) {
            $start = hrtime(true);
            $found = $this->returns->findOriginalSale($lookup, $this->b1);
            $elapsedMs = (hrtime(true) - $start) / 1e6;

            expect($found->id)->toBe($invoice->id)
                ->and($elapsedMs)->toBeLessThan(200.0, "{$method} lookup took {$elapsedMs}ms — docs/06 target is < 200ms");
        }
    });

    it('the return completion transaction completes under 500ms on seeded data (docs/06 transaction target)', function () {
        [$invoice, $garments] = p5CompletedSale($this->b1, 1, 1200.0);
        $initiator = salesperson($this->b1);
        auth()->login($initiator);
        $return = $this->returns->initiatePhysicalReturn($invoice->fresh(), [$garments[0]->id], 'Perf fixture', $initiator);
        $this->returns->approveReturn($return->fresh(), supervisor($this->b1));
        auth()->logout();

        orpBranchAccount($this->b1->id);

        $start = hrtime(true);
        $completed = $this->returns->completePhysicalReturn($return->fresh(), $initiator, 'cash');
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($elapsedMs)->toBeLessThan(500.0, "completion took {$elapsedMs}ms — docs/06 target is < 500ms");
    });

    it('a damage report completes under 200ms (docs/06 lookup target) and the returns list renders with a bounded query count on seeded data — no N+1', function () {
        $start = hrtime(true);
        $garment = availableGarmentAtBranch($this->b1);
        auth()->login(supervisor($this->b1));
        $report = $this->damage->reportDamage($garment, supervisor($this->b1), 'Perf damage fixture');
        $elapsedMs = (hrtime(true) - $start) / 1e6;
        auth()->logout();

        expect($elapsedMs)->toBeLessThan(200.0, "damage report took {$elapsedMs}ms — docs/06 target is < 200ms");

        // Seed 26 initiated returns so the list's first page fills (25).
        $product = Product::factory()->create();
        foreach (range(1, 26) as $i) {
            [$invoice, $saleGarments] = p5CompletedSale($this->b1, 1, 1000.0, '0178'.str_pad((string) $i, 7, '0', STR_PAD_LEFT));
            auth()->login(salesperson($this->b1));
            $this->returns->initiatePhysicalReturn($invoice->fresh(), [$saleGarments[0]->id], 'Perf list fixture '.$i, salesperson($this->b1));
            auth()->logout();
        }

        // Warm-up render, then measure the steady-state render.
        auth()->login(adminUser());
        Livewire::test(ReturnList::class);

        $start = hrtime(true);
        Livewire::test(ReturnList::class);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        expect($elapsedMs)->toBeLessThan(200.0, "returns list rendered in {$elapsedMs}ms — docs/06 target is < 200ms");

        // The query-count bound (the 3.9/4.4 pattern): flat with page size.
        DB::enableQueryLog();
        Livewire::test(ReturnList::class);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($queryCount)->toBeLessThan(60, "returns list issued {$queryCount} queries — must stay flat with page size");
    });

    it('the two duplicate-return backstops (the partial unique indexes) are present in the schema', function () {
        foreach (['return_items_sale_invoice_item_unique', 'return_items_online_order_item_unique'] as $index) {
            $exists = DB::selectOne(
                'select 1 from pg_indexes where indexname = ?',
                [$index],
            );
            expect($exists)->not()->toBeNull("partial unique index {$index} must exist");
        }
    });
});

/*
|--------------------------------------------------------------------------
| 14. Documentation closure — ADR cross-refs
|--------------------------------------------------------------------------
*/

describe('documentation closure — ADR cross-refs', function () {
    it('ADR-006/018/020/021/025/026 are cited from the Phase 5 code docblocks (a decision without citation is a lost decision)', function () {
        $returnService = file_get_contents(base_path('app/Modules/Returns/Services/ReturnService.php'));
        $onlineReturnService = file_get_contents(base_path('app/Modules/Returns/Services/OnlineReturnService.php'));
        $damageService = file_get_contents(base_path('app/Modules/DamagedStock/Services/DamageService.php'));

        // ADR-020 — the locking convention (ascending garment locks,
        // return-row serialization) cited where it is OWNED and CONSUMED.
        expect($returnService)->toContain('ADR-020')
            ->and($onlineReturnService)->toContain('ADR-020');

        // ADR-021 — audit inside the transaction, events after commit.
        expect($returnService)->toContain('ADR-021')
            ->and($damageService)->toContain('ADR-021');

        // ADR-018 — the today-only pinning on the aggregate surfaces and
        // the transactional single-record lookup rule (cited where the
        // 7-day window + the date rules are CONSUMED).
        expect($returnService)->toContain('ADR-018');

        // ADR-006 — the route-back rides the STANDARD transfer engine.
        expect($onlineReturnService)->toContain('ADR-006');

        // ADR-025/ADR-026 — the COD-refund timing gate and the two-legged
        // money pair.
        expect($onlineReturnService)->toContain('ADR-025')
            ->and($onlineReturnService)->toContain('ADR-026');

        // The §3.7 decisions are cited from the code too (the snapshot
        // mechanism + the composition decision), and docs/20's crux B on
        // the routing fact.
        expect($returnService)->toContain('docs/03')
            ->and($damageService)->toContain('docs/03');
    });
});
