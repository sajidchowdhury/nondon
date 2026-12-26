<?php

/*

|--------------------------------------------------------------------------
| Session 6.3 — SaleCollectionListener: the SaleCompleted → sale_collection writer
|--------------------------------------------------------------------------
|
| Closes the loop Phase 3 opened (docs/23 §Session 6.3 deliverable 1,
| §3.7 decisions 1 + 4, ADR-027). Every acceptance criterion of the
| listener half gets a named test:
|
|  - REGISTRATION + POST-COMMIT DISCIPLINE: a REAL SaleService::complete()
|    posts the cash leg through the registered listener (the end-to-end
|    proof that the SaleCompleted anchor is consumed); the structural proof
|    that SaleService dispatches AFTER its transaction and that the
|    listener opens its OWN transaction; a cash-posting refusal never
|    rolls the committed sale back.
|  - THE CASH LEGS (decision 1): ONE credit per cash-method payment row —
|    a fully cash sale; a partial cash + bKash sale (exactly the cash leg);
|    two cash rows (two credits, each named in the notes); a fully
|    non-cash sale (zero rows AND no account provisioned); the COMPLETING
|    USER's account (a supervisor's sale credits the supervisor).
|  - THE FLAG IS THE TRUTH (decision 14 — forward-only): is_cash_method is
|    read at handling time, not the method NAME; a deactivated method's
|    row still resolves and still decides.
|  - IDempotency: a re-fired event posts nothing (double dispatch).
|  - THE NAMED FAILURE MODE: an INACTIVE salesperson account refuses the
|    posting — zero rows, logged (never silent), the SALE stands; a manual
|    re-trigger after reactivation posts it.
|  - MONEY-ONLY: zero garment movement, zero status change (Phase 6 rule);
|    the branch drawer is NEVER credited by a sale (funded by handovers);
|    the rule-11 type-set guard (the flow introduces ONLY sale_collection).
|  - @deferred(Phase 8): offline-synced invoices are skipped.
|
| Helpers are scl-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Listeners\SaleCollectionListener;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Cash\Support\SaleCollectionResult;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Events\SaleCompleted;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->listener = app(SaleCollectionListener::class);
    $this->ledger = app(CashLedgerService::class);
    $this->queries = app(CashQueryService::class);

    $this->branch = Branch::where('code', 'B1')->first();

    // The listener is LIVE in the container (CashServiceProvider). Tests
    // that need an isolated handle() call build their sale through
    // sclSale(), which fakes SaleCompleted for THAT sale; the end-to-end
    // tests pass $isolated = false so the real dispatch runs the listener.
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, scl-prefixed)
|--------------------------------------------------------------------------
*/

/**
 * A REAL completed sale through SaleService (the listener does NOT run —
 * SaleCompleted is faked in beforeEach). Returns the invoice, the sold
 * garment and the seller.
 *
 * @param  array<int, array{method: string, amount: float, reference?: string}>  $payments
 * @return array{0: SaleInvoice, 1: Garment, 2: User}
 */
function sclSale(Branch $branch, array $payments = [['method' => 'cash', 'amount' => 1000]], ?User $seller = null, bool $isolated = true): array
{
    $seller ??= salesperson($branch);

    if ($isolated) {
        // The isolated shape: the REAL sale (SaleService unchanged) with
        // SaleCompleted faked for this test — the test then dispatches the
        // event itself through the real listener.
        Event::fake([SaleCompleted::class]);
    }

    [$product] = productWithPrice(1000, 500);
    $garment = availableGarmentAtBranch($branch, $product);

    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'items' => [['garment_id' => $garment->id, 'discount' => 0]],
        'payments' => $payments,
    ]);

    return [$invoice->fresh(), $garment->fresh(), $seller->fresh()];
}

/** The sale_collection rows an invoice carries. */
function sclRows(int $invoiceId)
{
    return CashTransaction::query()
        ->where('transaction_type', CashTransaction::TYPE_SALE_COLLECTION)
        ->where('reference_type', CashTransaction::REFERENCE_TYPE_SALE_INVOICE)
        ->where('reference_id', $invoiceId)
        ->orderBy('id')
        ->get();
}

function sclAccount(User $user): ?CashAccount
{
    return CashAccount::query()
        ->where('account_type', CashAccount::TYPE_SALESPERSON)
        ->where('user_id', $user->id)
        ->first();
}

/** The global set of transaction types currently in the ledger. */
function sclLedgerTypeSet(): array
{
    return CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
}

/*
|--------------------------------------------------------------------------
| Registration + post-commit discipline
|--------------------------------------------------------------------------
*/

describe('registration and post-commit discipline', function () {
    it('posts the cash leg when a REAL sale completes — the listener is registered on SaleCompleted and runs after the sale', function () {
        $salesperson = salesperson($this->branch);

        // The REAL flow, un-isolated: SaleService dispatches SaleCompleted
        // after its commit; CashServiceProvider's registered listener posts.
        [$invoice, , $seller] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]], $salesperson, isolated: false);

        $rows = sclRows($invoice->id);

        expect($rows)->toHaveCount(1, 'the registered listener posted exactly one credit')
            ->and((float) $rows->first()->amount)->toBe(1000.0)
            ->and((float) sclAccount($seller)->current_balance)->toBe(1000.0, 'the cash landed on the SALESPERSON account');

        $branchAccount = CashAccount::query()
            ->where('account_type', CashAccount::TYPE_BRANCH)
            ->where('branch_id', $this->branch->id)
            ->firstOrFail();

        expect((float) $branchAccount->current_balance)->toBe(0.0, 'the branch drawer is funded BY handovers — never by sales (decision 1)');
    });

    it('is registered in CashServiceProvider and nowhere else (the module provider convention)', function () {
        $provider = file_get_contents(app_path('Modules/Cash/CashServiceProvider.php'));

        expect($provider)->toContain('Event::listen(SaleCompleted::class, SaleCollectionListener::class)')
            ->and($provider)->toContain('use App\Modules\Cash\Listeners\SaleCollectionListener;');

        // SaleService carries NO listener wiring — its only 6.3 change was
        // the dispatch TIMING (the structural test below pins it).
        $saleService = file_get_contents(app_path('Modules/Sales/Services/SaleService.php'));

        // SaleService imports NOTHING from the Cash module and registers
        // no listener (Pest's toContain is variadic — needles only).
        expect($saleService)->not->toContain('App\\Modules\\Cash')
            ->not->toContain('->listen(');
    });

    it('dispatches SaleCompleted AFTER the sale transaction — and the listener opens its OWN transaction (ADR-021, decision 4)', function () {
        $saleService = file_get_contents(app_path('Modules/Sales/Services/SaleService.php'));

        // The transaction's RESULT is captured, never returned directly —
        // a `return DB::transaction(...)` would make everything after it
        // (the dispatch) unreachable dead code (caught live in this
        // session's own implementation — pinned structurally).
        expect($saleService)->toContain('$invoice = DB::transaction(function () use (')
            ->not->toContain('return DB::transaction(');

        $transactionEnd = strpos($saleService, "return \$invoice->fresh();\n        });");
        $dispatch = strpos($saleService, 'event(new SaleCompleted(');

        expect($transactionEnd)->not->toBeFalse('the sale transaction closure is where the test expects it')
            ->and($dispatch)->not->toBeFalse()
            ->and($dispatch)->toBeGreaterThan($transactionEnd, 'the dispatch sits AFTER DB::transaction() returns — outside the sale transaction');

        // Exactly one dispatch in the whole service.
        expect(substr_count($saleService, 'event(new SaleCompleted('))->toBe(1);

        $listener = file_get_contents(app_path('Modules/Cash/Listeners/SaleCollectionListener.php'));

        expect($listener)->toContain('DB::transaction(function () use ($invoice, $legs)')
            ->and(substr_count($listener, 'DB::transaction('))->toBe(1, 'the listener opens exactly ONE transaction of its own');
    });

    it('never rolls the committed sale back for a cash-posting failure — the SALE stands, the refusal is logged', function () {
        $salesperson = salesperson($this->branch);

        // The account exists and is INACTIVE (the admin off-switch) BEFORE
        // the sale is run — un-isolated, so the REAL dispatch runs the
        // listener inside SaleService::complete().
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        $account->update(['is_active' => false]);

        Log::spy();

        [$invoice, $garment] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]], $salesperson, isolated: false);

        // THE SALE STANDS: completed, paid, the garment sold.
        expect($invoice->status)->toBe(SaleInvoice::STATUS_COMPLETED)
            ->and($garment->current_status)->toBe(Garment::STATUS_SOLD);

        // THE NAMED FAILURE MODE: zero rows, logged with the invoice and the
        // account named — never a silent skip, never an exception into the
        // POS flow.
        expect(sclRows($invoice->id))->toHaveCount(0)
            ->and((float) $account->fresh()->current_balance)->toBe(0.0);

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'Sale collection REFUSED')
                && $context['invoice_id'] === $invoice->id
                && str_contains($context['reason'], 'INACTIVE')
        );
    });
});

/*
|--------------------------------------------------------------------------
| The cash legs (decision 1)
|--------------------------------------------------------------------------
*/

describe('the cash legs — ONE credit per cash-method payment row (decision 1)', function () {
    it('posts exactly the cash leg of a partial cash + bKash sale', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [
            ['method' => 'cash', 'amount' => 600],
            ['method' => 'bkash', 'amount' => 400, 'reference' => 'TRX-SCL-1'],
        ]);

        $result = $this->listener->handle(new SaleCompleted($invoice));

        $rows = sclRows($invoice->id);

        expect($result->wasPosted())->toBeTrue()
            ->and($result->postedTotal())->toBe(600.0)
            ->and($result->cashLegCount)->toBe(1)
            ->and($rows)->toHaveCount(1, 'the bKash leg is not drawer cash — exactly one row')
            ->and((float) $rows->first()->amount)->toBe(600.0)
            ->and((float) $rows->first()->balance_after)->toBe(600.0)
            ->and($rows->first()->performed_by)->toBe((int) $salesperson->id)
            ->and((float) sclAccount($salesperson)->current_balance)->toBe(600.0);
    });

    it('posts TWO credits for two cash payment rows on one invoice — each named with its cash leg position', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [
            ['method' => 'cash', 'amount' => 300],
            ['method' => 'cash', 'amount' => 700],
        ]);

        $result = $this->listener->handle(new SaleCompleted($invoice));

        $rows = sclRows($invoice->id);

        expect($rows)->toHaveCount(2)
            ->and($rows->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([300.0, 700.0])
            ->and($rows->pluck('balance_after')->map(fn ($b) => (float) $b)->all())->toBe([300.0, 1000.0], 'the balance chain under the lock')
            ->and($rows[0]->notes)->toContain('cash leg 1 of 2')
            ->and($rows[1]->notes)->toContain('cash leg 2 of 2')
            ->and((float) sclAccount($salesperson)->current_balance)->toBe(1000.0)
            ->and($result->postedTotal())->toBe(1000.0);
    });

    it('posts NOTHING for a fully non-cash sale — and provisions NO account (a touch that posts nothing is not a touch)', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [
            ['method' => 'bkash', 'amount' => 1000, 'reference' => 'TRX-SCL-2'],
        ]);

        $result = $this->listener->handle(new SaleCompleted($invoice));

        expect($result->status)->toBe(SaleCollectionResult::NO_CASH)
            ->and($result->rows)->toBe([])
            ->and(sclRows($invoice->id))->toHaveCount(0)
            ->and(CashTransaction::query()->where('transaction_type', CashTransaction::TYPE_SALE_COLLECTION)->count())->toBe(0)
            ->and(sclAccount($salesperson))->toBeNull('no account is provisioned when nothing is posted (decision 8)')
            ->and($this->queries->salespersonBalance($salesperson))->toBe(0.0);
    });

    it('credits the COMPLETING USER — a supervisor\'s sale lands on the supervisor\'s own account (every selling user is provisionable)', function () {
        $supervisor = supervisor($this->branch);

        [$invoice, , $seller] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]], $supervisor);

        $this->listener->handle(new SaleCompleted($invoice));

        $account = sclAccount($supervisor);

        expect($account)->not->toBeNull()
            ->and((int) $account->user_id)->toBe((int) $seller->id)
            ->and($account->branch_id)->toBeNull('the salesperson account carries NO branch (decision 8)')
            ->and((float) $account->current_balance)->toBe(1000.0);
    });

    it('writes the row with the sale_invoice reference, the app-side performed_at, and the METHOD named in the notes', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $before = now();

        $this->listener->handle(new SaleCompleted($invoice));

        $row = sclRows($invoice->id)->first();

        expect($row->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_SALE_INVOICE)
            ->and((int) $row->reference_id)->toBe((int) $invoice->id)
            ->and($row->performed_at)->not->toBeNull()
            ->and($row->performed_at->timestamp)->toBeGreaterThanOrEqual($before->copy()->subSecond()->timestamp, 'performed_at is the APP clock (decision 16), not a DB default')
            ->and($row->notes)->toContain('Cash')
            ->and($row->notes)->toContain('payment #'.$invoice->payments->first()->id)
            ->and((int) $row->performed_by)->toBe((int) $salesperson->id);
    });

    it('is idempotent per invoice — a re-fired event posts NOTHING (the re-record guard, double dispatch)', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $first = $this->listener->handle(new SaleCompleted($invoice));
        $second = $this->listener->handle(new SaleCompleted($invoice));
        $third = $this->listener->handle(new SaleCompleted($invoice->fresh()));

        expect($first->wasPosted())->toBeTrue()
            ->and($second->status)->toBe(SaleCollectionResult::ALREADY_RECORDED)
            ->and($second->rows)->toBe([])
            ->and($third->status)->toBe(SaleCollectionResult::ALREADY_RECORDED)
            ->and(sclRows($invoice->id))->toHaveCount(1, 'exactly one credit — never duplicated')
            ->and((float) sclAccount($salesperson)->current_balance)->toBe(1000.0);
    });
});

/*
|--------------------------------------------------------------------------
| The flag is the truth (decision 14 — forward-only)
|--------------------------------------------------------------------------
*/

describe('is_cash_method is read at handling time — the flag, never the method NAME (decision 14)', function () {
    it('posts NOTHING when the method named "cash" is flagged NOT cash — the name is not the truth', function () {
        PaymentMethod::where('name', 'cash')->update(['is_cash_method' => false]);

        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $result = $this->listener->handle(new SaleCompleted($invoice));

        expect($result->status)->toBe(SaleCollectionResult::NO_CASH)
            ->and(sclRows($invoice->id))->toHaveCount(0)
            ->and(sclAccount($salesperson))->toBeNull();
    });

    it('posts a custom method flagged as cash — and a DEACTIVATED method\'s row still resolves and still decides (soft-deactivation keeps the row)', function () {
        $method = PaymentMethod::factory()->create([
            'name' => 'drawer_cash_2',
            'display_name' => 'Drawer Cash 2',
            'is_cash_method' => true,
            'requires_reference' => false,
        ]);

        [$invoice] = sclSale($this->branch, [['method' => 'drawer_cash_2', 'amount' => 1000]]);

        // Deactivated AFTER the sale (soft-deactivation: the row stays).
        $method->update(['is_active' => false]);

        $result = $this->listener->handle(new SaleCompleted($invoice));

        expect($result->wasPosted())->toBeTrue('the flag on the deactivated row still decides')
            ->and(sclRows($invoice->id)->first()->notes)->toContain('Drawer Cash 2');
    });
});

/*
|--------------------------------------------------------------------------
| The named failure mode (decision 8)
|--------------------------------------------------------------------------
*/

describe('the named failure mode — an INACTIVE salesperson account', function () {
    it('refuses the posting: zero rows, REFUSED with the reason named, logged — never a silent skip', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        $account->update(['is_active' => false]);

        Log::spy();

        $result = $this->listener->handle(new SaleCompleted($invoice));

        expect($result->status)->toBe(SaleCollectionResult::REFUSED)
            ->and($result->rows)->toBe([])
            ->and($result->cashLegCount)->toBe(1)
            ->and($result->reason)->toContain('INACTIVE')
            ->and($result->reason)->toContain('#'.$account->id)
            ->and(sclRows($invoice->id))->toHaveCount(0)
            ->and((float) $account->fresh()->current_balance)->toBe(0.0);

        Log::shouldHaveReceived('warning')->once();
    });

    it('posts on the manual re-trigger once the admin reactivates the account (decision 4: "the posting is retried")', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        $account->update(['is_active' => false]);

        $refused = $this->listener->handle(new SaleCompleted($invoice));

        expect($refused->status)->toBe(SaleCollectionResult::REFUSED);

        $account->update(['is_active' => true]);

        $retried = $this->listener->handle(new SaleCompleted($invoice));

        expect($retried->wasPosted())->toBeTrue()
            ->and(sclRows($invoice->id))->toHaveCount(1)
            ->and((float) $account->fresh()->current_balance)->toBe(1000.0);
    });
});

/*
|--------------------------------------------------------------------------
| Money-only + the type-set guard
|--------------------------------------------------------------------------
*/

describe('money-only — the money-only phase rule + the rule-11 type-set guard', function () {
    it('writes NO garment movement and changes NO garment status', function () {
        [$invoice, $garment] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $movementsBefore = InventoryMovement::count();
        $statusBefore = $garment->current_status;

        $this->listener->handle(new SaleCompleted($invoice));

        expect(InventoryMovement::count())->toBe($movementsBefore, 'the listener records money, never inventory')
            ->and($garment->fresh()->current_status)->toBe($statusBefore);
    });

    it('introduces ONLY sale_collection rows (the CourierSettlementTest :709 pattern)', function () {
        [$invoice] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $typesBefore = sclLedgerTypeSet();

        $this->listener->handle(new SaleCompleted($invoice));

        $introduced = array_values(array_diff(sclLedgerTypeSet(), $typesBefore));

        expect($introduced)->toBe([CashTransaction::TYPE_SALE_COLLECTION]);
    });

    it('surfaces on the branch summary as "cash not yet handed over" — the closing\'s informational line (decision 5)', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        $this->listener->handle(new SaleCompleted($invoice));

        $summary = $this->queries->branchAccountsSummary($this->branch);

        expect($summary['not_yet_handed_over'])->toBe(1000.0)
            ->and($this->queries->salespersonBalance($salesperson))->toBe(1000.0);
    });
});

/*
|--------------------------------------------------------------------------
| @deferred(Phase 8)
|--------------------------------------------------------------------------
*/

describe('offline-synced invoices', function () {
    it('is SKIPPED — zero rows, no account (Phase 8 owns offline cash recognition)', function () {
        [$invoice, , $salesperson] = sclSale($this->branch, [['method' => 'cash', 'amount' => 1000]]);

        SaleInvoice::query()->whereKey($invoice->id)->update(['is_offline_sale' => true]);

        $result = $this->listener->handle(new SaleCompleted($invoice->fresh()));

        expect($result->status)->toBe(SaleCollectionResult::SKIPPED)
            ->and($result->reason)->toContain('Phase 8')
            ->and(sclRows($invoice->id))->toHaveCount(0)
            ->and(sclAccount($salesperson))->toBeNull();
    });
});
