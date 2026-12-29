<?php

/*

|--------------------------------------------------------------------------
| Session 6.7 — Cash UI I: the screens walk the real service path
|--------------------------------------------------------------------------
|
| Every surface is driven through Livewire against the REAL services (the
| CourierSettlementTest "UI" pattern) — ZERO business logic in the components
| means every outcome below is the SERVICE's, rendered:
|
|  - HANDOVERS: create (balance shown, the custody refusal rendered verbatim,
|    the redirect), view + receive (match / mismatch copy + the residue),
|    the list scoping (a salesperson sees only their rows; a supervisor the
|    branch's; the ADR-018 today pin for non-admins).
|  - CLOSINGS: create (the ledger-derived breakdown asserted term by term,
|    the informational residue line, the preview difference, the redirect,
|    the double-submit named error), the list (branch scope + the admin's
|    branch filter), the immutable view + the resolution panel.
|  - DISCREPANCIES: the queue lists the pending pair; the two resolution
|    screens walk CashDiscrepancyService with EXPLICIT adjustments (the
|    red line: no "deduct" affordance exists — asserted structurally).
|  - ACCOUNTS: the browser (balances, the opening-balance action — admin
|    only, reason mandatory, the ledger row + mirror + audit), the ledger
|    view (rows, the ?date= preset, the type filter).
|  - STRUCTURAL: kit resolution, balanced directives, no off-brand colors,
|    no native onclick / wire:confirm, no supplier/cost strings on any cash
|    screen (the sensitive-data sweep).
|
| Helpers are cuif-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Http\Livewire\Accounts\CashAccountBrowser;
use App\Modules\Cash\Http\Livewire\Accounts\CashLedgerView;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingCreate;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingList;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingView;
use App\Modules\Cash\Http\Livewire\Discrepancies\CashClosingResolve;
use App\Modules\Cash\Http\Livewire\Discrepancies\CashDiscrepancyQueue;
use App\Modules\Cash\Http\Livewire\Discrepancies\CashHandoverResolve;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverCreate;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverList;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverView;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashDiscrepancyService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->ledger = app(CashLedgerService::class);
    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->salesperson = salesperson($this->b1);
    $this->supervisor = supervisor($this->b1);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/** Fund a salesperson's account the honest way and return it. */
function cuifFund(CashLedgerService $ledger, $salesperson, float $amount): CashAccount
{
    $account = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));
    DB::transaction(fn () => $ledger->post($account, 'opening_balance', $amount, null, null, adminUser(), 'cuif fixture'));

    return $account->fresh();
}

/** A REAL mismatched handover at B1 (500 entered, 450 counted) — committed. */
function cuifMismatched(CashLedgerService $ledger, Branch $branch): array
{
    $salesperson = salesperson($branch);
    $supervisor = supervisor($branch);

    cuifFund($ledger, $salesperson, 500);

    $handovers = app(CashHandoverService::class);
    $handover = $handovers->initiate($salesperson->fresh(), $supervisor->fresh(), 500);
    $handovers->receive($handover->fresh(), $supervisor->fresh(), 450, 'short');

    return [$handover->fresh(), $salesperson->fresh(), $supervisor->fresh()];
}

/*
|--------------------------------------------------------------------------
| Handovers
|--------------------------------------------------------------------------
*/

describe('handovers — initiate, list, receive', function () {
    it('CREATE: shows the salesperson\'s balance, records the handover through the service, redirects — and renders the custody refusal verbatim', function () {
        cuifFund($this->ledger, $this->salesperson, 400);
        auth()->login($this->salesperson->fresh());

        $component = Livewire::test(CashHandoverCreate::class)
            ->assertSet('balance', 400.0)
            ->assertViewHas('receivers', fn ($receivers) => collect($receivers)->contains('id', (int) $this->supervisor->id));

        // The custody rule, rendered (the amount exceeds the balance).
        $component->set('amount', '999')
            ->set('receivingSupervisorId', (string) $this->supervisor->id)
            ->call('initiateHandover');

        $component->assertSet('errorMessage', fn ($message) => str_contains($message, '999.00') && str_contains($message, '400.00') && str_contains($message, 'you do not hold'));

        expect(CashHandover::count())->toBe(0);

        // The honest amount → recorded + redirected.
        $component->set('amount', '300')
            ->set('notes', 'end of morning')
            ->call('initiateHandover')
            ->assertRedirect(route('cash.handovers.show', CashHandover::first()));

        $handover = CashHandover::first();

        expect($handover->status)->toBe('pending')
            ->and((float) $handover->salesperson_entered_amount)->toBe(300.0)
            ->and((int) $handover->to_user_id)->toBe((int) $this->supervisor->id);
    });

    it('CREATE: the amount comes FILLED IN with the whole cash in hand, and the two steps of a day are on the page — nothing to hand over when the box is empty (owner report 2026-12-29)', function () {
        cuifFund($this->ledger, $this->salesperson, 400);
        auth()->login($this->salesperson->fresh());

        Livewire::test(CashHandoverCreate::class)
            ->assertSet('amount', '400.00', 'hand everything over is the default — one less number to type')
            ->assertSee('How a day\'s cash closes')
            ->assertSee('Hand over your cash');

        // An empty box: no amount, and the screen says so instead of offering a form.
        $empty = salesperson($this->b1);
        auth()->login($empty->fresh());

        Livewire::test(CashHandoverCreate::class)
            ->assertSet('amount', '')
            ->assertSee('You have no cash to hand over')
            ->assertDontSee('Record handover');
    });

    it('LIST: the addressed colleague finds the handover under "Waiting for you to count" and confirms the count RIGHT THERE — the same service, the money moves once', function () {
        $giver = $this->salesperson;
        $colleague = salesperson($this->b1);   // no receive token — any active colleague may count

        cuifFund($this->ledger, $giver, 200);
        $handover = app(CashHandoverService::class)->initiate($giver->fresh(), $colleague->fresh(), 200);

        auth()->login($colleague->fresh());

        // Before: the colleague must be able to FIND it (own rows + rows addressed to them).
        Livewire::test(CashHandoverList::class)
            ->assertViewHas('waitingForMe', fn ($waiting) => $waiting->count() === 1 && (int) $waiting->first()->id === (int) $handover->id)
            ->assertViewHas('handovers', fn ($page) => $page->total() === 1, 'the row addressed to the colleague is visible to them')
            ->assertSee('Waiting for you to count (1)')
            ->assertSee('200.00');

        // A count larger than the giver holds: the service's named refusal, rendered on the list.
        Livewire::test(CashHandoverList::class)
            ->set('counted.'.$handover->id, '999')
            ->call('quickReceive', (int) $handover->id)
            ->assertSet('countError', fn ($m) => str_contains($m, 'EXCEEDS') && str_contains($m, '200.00'));

        expect($handover->fresh()->status)->toBe('pending');

        // Someone else on the same branch is not the addressed counter — refused by the service.
        $other = salesperson($this->b1);
        auth()->login($other->fresh());

        Livewire::test(CashHandoverList::class)
            ->set('counted.'.$handover->id, '200')
            ->call('quickReceive', (int) $handover->id)
            ->assertSet('countError', fn ($m) => str_contains($m, 'not the addressed receiver'));

        // The honest count: matched, the giver's box empties, the drawer takes it.
        auth()->login($colleague->fresh());

        Livewire::test(CashHandoverList::class)
            ->set('counted.'.$handover->id, '200')
            ->call('quickReceive', (int) $handover->id)
            ->assertSet('notice', fn ($n) => str_contains($n, 'You counted 200.00') && str_contains($n, 'cash box is empty'))
            ->assertViewHas('waitingForMe', fn ($waiting) => $waiting->count() === 0, 'counted — no longer waiting');

        $drawer = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->first();

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_MATCHED)
            ->and(app(CashQueryService::class)->salespersonBalance($giver))->toBe(0.0)
            ->and((float) $drawer->fresh()->current_balance)->toBe(200.0)
            ->and(CashTransaction::where('reference_type', 'cash_handover')->where('reference_id', $handover->id)->count())->toBe(2, 'exactly one pair of legs');
    });

    it('CREATE + RECEIVE: the counter can be ANY active colleague of the branch — a salesperson counts too (owner decision 2026-12-29)', function () {
        $salesperson = salesperson($this->b1);
        cuifFund($this->ledger, $salesperson, 500);
        auth()->login($salesperson->fresh());

        $colleague = salesperson($this->b1);
        $elsewhere = salesperson($this->b2);
        $inactive = salesperson($this->b1);
        $inactive->update(['is_active' => false]);

        expect($colleague->can('cash.handover.receive'))->toBeFalse()   // no token, no designation
            ->and($colleague->can('receive', CashHandover::class))->toBeTrue();

        Livewire::test(CashHandoverCreate::class)
            ->assertViewHas('receivers', fn ($receivers) => collect($receivers)->contains('id', $colleague->id)
                && collect($receivers)->contains('id', $this->supervisor->id)
                && collect($receivers)->doesntContain('id', $elsewhere->id)
                && collect($receivers)->doesntContain('id', $inactive->id)
                && collect($receivers)->doesntContain('id', $salesperson->id))
            ->set('amount', '200')
            ->set('receivingSupervisorId', (string) $colleague->id)
            ->call('initiateHandover')
            ->assertRedirect(route('cash.handovers.show', CashHandover::first()));

        $handover = CashHandover::first();
        expect((int) $handover->to_user_id)->toBe($colleague->id);

        // The colleague opens it and counts it — nothing else asked of them.
        auth()->login($colleague->fresh());
        $this->get(route('cash.handovers.show', $handover))->assertStatus(200);

        Livewire::test(CashHandoverView::class, ['handover' => $handover])
            ->assertViewHas('canReceive', true)
            ->set('countedAmount', '200')
            ->call('receiveHandover')
            ->assertSet('outcome.matched', true);

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_MATCHED);
    });

    it('VIEW + RECEIVE: the addressed supervisor counts 450 against 500 — the mismatch copy names the residue, the counted amount moved, the service wrote the audit', function () {
        $salesperson = salesperson($this->b1);
        cuifFund($this->ledger, $salesperson, 500);

        $handovers = app(CashHandoverService::class);
        $pending = $handovers->initiate($salesperson->fresh(), $this->supervisor->fresh(), 500);

        auth()->login($this->supervisor->fresh());

        Livewire::test(CashHandoverView::class, ['handover' => $pending])
            ->assertViewHas('canReceive', true)
            ->assertDontSee('Waiting to be counted')
            ->set('countedAmount', '450')
            ->set('note', 'a bundle of 50 was missing')
            ->call('receiveHandover')
            ->assertSet('outcome.matched', false)
            ->assertSet('outcome.residue', '50.00')
            ->assertSee('Counts differ')
            ->assertSee('stays on the salesperson')
            ->assertSee('450.00');

        $fresh = $pending->fresh();

        expect($fresh->status)->toBe('mismatched')
            ->and((float) $fresh->discrepancy_amount)->toBe(50.0)
            ->and(CashTransaction::where('reference_type', 'cash_handover')->count())->toBe(2)
            ->and(AuditLog::where('action', 'handover.mismatch')->count())->toBe(1);
    });

    it('VIEW: a non-receiver sees no count form and the pending copy; the typed refusals render verbatim on receive', function () {
        $salesperson = salesperson($this->b1);
        cuifFund($this->ledger, $salesperson, 500);
        $pending = app(CashHandoverService::class)->initiate($salesperson->fresh(), $this->supervisor->fresh(), 500);

        auth()->login($salesperson->fresh());

        Livewire::test(CashHandoverView::class, ['handover' => $pending])
            ->assertViewHas('canReceive', false)
            ->assertSee('Only the colleague named on this handover can count it.');

        auth()->login(supervisor($this->b1));

        Livewire::test(CashHandoverView::class, ['handover' => $pending])
            ->assertViewHas('canReceive', false)
            ->set('countedAmount', '450')
            ->call('receiveHandover')
            ->assertSet('errorMessage', fn ($message) => str_contains($message, 'not the addressed receiver'));

        auth()->login($this->supervisor->fresh());

        Livewire::test(CashHandoverView::class, ['handover' => $pending])
            ->set('countedAmount', '600')
            ->call('receiveHandover')
            ->assertSet('errorMessage', fn ($message) => str_contains($message, 'EXCEEDS') && str_contains($message, '500.00'));
    });

    it('LIST: a salesperson sees ONLY their own rows; a supervisor sees the branch\'s and is today-pinned; the admin may widen the range', function () {
        $mine = salesperson($this->b1);
        $theirs = salesperson($this->b1);
        $other = salesperson($this->b2);

        foreach ([[$mine, $this->supervisor], [$theirs, $this->supervisor], [$other, supervisor($this->b2)]] as [$seller, $receiver]) {
            cuifFund($this->ledger, $seller, 100);
            app(CashHandoverService::class)->initiate($seller->fresh(), $receiver->fresh(), 100);
        }

        auth()->login($mine->fresh());

        Livewire::test(CashHandoverList::class)
            ->assertViewHas('dateFilterLocked', true)
            ->assertViewHas('handovers', fn ($page) => $page->total() === 1 && (int) $page->first()->from_user_id === (int) $mine->id);

        auth()->login($this->supervisor->fresh());

        Livewire::test(CashHandoverList::class)
            ->assertViewHas('dateFilterLocked', true)
            // A crafted wide range is IGNORED server-side (ADR-018).
            ->set('dateFrom', '2020-01-01')
            ->assertViewHas('handovers', fn ($page) => $page->total() === 2, 'the branch\'s two rows — never the other branch\'s');

        auth()->login(adminUser());

        Livewire::test(CashHandoverList::class)
            ->assertViewHas('dateFilterLocked', false)
            ->assertViewHas('handovers', fn ($page) => $page->total() === 3, 'the admin sees every branch');
    });
});

/*
|--------------------------------------------------------------------------
| Closings
|--------------------------------------------------------------------------
*/

describe('closings — the breakdown, submit, the immutable view', function () {
    it('CREATE: the breakdown is the ledger\'s (each term asserted), the residue is informational, the preview difference is live, submit redirects', function () {
        $branchAccount = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->first();
        $yesterday = now()->subDay()->toDateString();

        // Yesterday's closing counted 1000 → today's opening.
        DB::table('cash_transactions')->insert([
            'cash_account_id' => $branchAccount->id, 'transaction_type' => 'handover_in', 'amount' => 1000, 'balance_after' => 1000,
            'reference_type' => 'cash_handover', 'reference_id' => 1, 'performed_by' => $this->admin->id, 'performed_at' => $yesterday.' 10:00:00', 'notes' => 'cuif',
        ]);
        CashAccount::query()->whereKey($branchAccount->id)->update(['current_balance' => 1000]);

        $supervisor = supervisor($this->b1);
        $prev = app(CashClosingService::class)->submit($this->b1, $supervisor, $yesterday, 1000);

        // Today: a handover_in 500 + a refund 200 → expected 1000 + 500 − 200 = 1300.
        DB::table('cash_transactions')->insert([
            'cash_account_id' => $branchAccount->id, 'transaction_type' => 'handover_in', 'amount' => 500, 'balance_after' => 1500,
            'reference_type' => 'cash_handover', 'reference_id' => 2, 'performed_by' => $this->admin->id, 'performed_at' => now()->setTime(9, 0)->toDateTimeString(), 'notes' => 'cuif',
        ]);
        DB::table('cash_transactions')->insert([
            'cash_account_id' => $branchAccount->id, 'transaction_type' => 'refund_disbursement', 'amount' => -200, 'balance_after' => 1300,
            'reference_type' => 'return', 'reference_id' => 3, 'performed_by' => $this->admin->id, 'performed_at' => now()->setTime(11, 0)->toDateTimeString(), 'notes' => 'cuif',
        ]);
        CashAccount::query()->whereKey($branchAccount->id)->update(['current_balance' => 1300]);

        // A salesperson holding 300 — the informational line, never in expected.
        cuifFund($this->ledger, salesperson($this->b1), 300);

        auth()->login($supervisor->fresh());

        Livewire::test(CashClosingCreate::class)
            ->assertSet('closingDate', now()->toDateString())
            ->assertViewHas('breakdown', fn ($b) => (float) $b['opening_cash'] === 1000.0
                && (float) $b['handover_in'] === 500.0
                && (float) $b['refunds'] === 200.0
                && (float) $b['expenses'] === 0.0
                && (float) $b['expected_closing_cash'] === 1300.0
                && (float) $b['salesperson_residue'] === 300.0
                && $b['window']['start']->format('Y-m-d H:i') === now()->toDateString().' 00:00')
            // The figure is the ledger's as ever (decision 5) — only the words
            // changed (the owner's report, 2026-12-29): "Should be in the
            // drawer", and the residue line reads "not part of this count".
            ->assertSee('Should be in the drawer')
            ->assertSee('1,300.00')
            ->assertSee('not part of this count')
            ->assertSee('300.00')
            ->set('countedCash', '1250')
            ->assertSee('-50.00')
            ->call('submitClosing')
            ->assertRedirect(route('cash.closings.show', CashClosing::where('branch_id', $this->b1->id)->where('closing_date', now()->toDateString())->first()));

        $closing = CashClosing::where('branch_id', $this->b1->id)->where('closing_date', now()->toDateString())->first();

        expect((float) $closing->expected_closing_cash)->toBe(1300.0)
            ->and((float) $closing->counted_cash)->toBe(1250.0)
            ->and((float) $closing->discrepancy)->toBe(-50.0);
    });

    it('CREATE — "Close the day": step 1 shows WHO still holds cash and what waits for the count, step 2 keeps the ledger figure, and the hints catch the owner\'s mismatch BEFORE it is saved', function () {
        $supervisor = $this->supervisor;
        $holder = $this->salesperson;

        // Nothing sold, nothing handed over: the finished state reads green.
        auth()->login($supervisor->fresh());

        Livewire::test(CashClosingCreate::class)
            ->assertViewHas('isToday', true)
            ->assertViewHas('holders', fn ($h) => $h === [])
            ->assertViewHas('pendingForMe', 0)
            ->assertSee('Everyone has handed over')
            ->assertSee('Step 1 of 2')
            ->assertSee('Step 2 of 2');

        // A salesperson still holding 300 — listed by name, NOT in the drawer's figure.
        cuifFund($this->ledger, $holder, 300);

        // …and a handover waiting for the SUPERVISOR's count.
        $other = salesperson($this->b1);
        cuifFund($this->ledger, $other, 500);
        app(CashHandoverService::class)->initiate($other->fresh(), $supervisor->fresh(), 500);

        Livewire::test(CashClosingCreate::class)
            ->assertViewHas('holders', fn ($h) => collect($h)->contains('id', (int) $holder->id) && collect($h)->firstWhere('id', (int) $holder->id)['balance'] === 300.0)
            ->assertViewHas('pendingForMe', 1)
            ->assertSee('1 handover is waiting for YOUR count.')
            ->assertSee($holder->full_name)
            ->assertSee('still in their cash box — not in the drawer')
            ->assertViewHas('breakdown', fn ($b) => (float) $b['expected_closing_cash'] === 0.0 && (float) $b['salesperson_residue'] === 800.0);

        // THE OWNER'S CASE: "he handed over 3000, had 1000 left, but typed 500 as
        // closing" — here the drawer should hold 0; typing a number that differs
        // is told what it means before anything is saved.
        $component = Livewire::test(CashClosingCreate::class);

        $component->set('countedCash', '800')
            ->assertSee('MORE than it should');

        $component->set('countedCash', '0')
            ->assertSee('exactly what it should');

        $component->set('countedCash', '-50')
            ->assertSee('short');

        expect(CashClosing::count())->toBe(0, 'nothing saved by the hints');

        // The supervisor holds cash too → their own line offers the hand-over.
        cuifFund($this->ledger, $supervisor, 150);

        Livewire::test(CashClosingCreate::class)
            ->assertViewHas('myCash', 150.0)
            ->assertSee('Hand over my cash');

        // A past day: nobody's cash box is involved — step 1 says so.
        Livewire::test(CashClosingCreate::class)
            ->set('closingDate', now()->subDay()->toDateString())
            ->assertViewHas('isToday', false)
            ->assertViewHas('holders', fn ($h) => $h === [])
            ->assertSee('A past day is closed from the drawer');
    });

    it('CREATE: the double-submit guard renders the named error; a future day and the salesperson are refused', function () {
        $supervisor = supervisor($this->b1);
        $existing = app(CashClosingService::class)->submit($this->b1, $supervisor, now()->toDateString(), 0);

        auth()->login($supervisor->fresh());

        Livewire::test(CashClosingCreate::class)
            ->set('countedCash', '0')
            ->call('submitClosing')
            ->assertSet('errorMessage', fn ($m) => str_contains($m, 'ALREADY submitted') && str_contains($m, '#'.$existing->id))
            ->set('countedCash', '')
            ->set('closingDate', now()->addDay()->toDateString())
            ->set('countedCash', '0')
            ->call('submitClosing')
            ->assertSet('errorMessage', fn ($m) => str_contains($m, 'has not happened yet'), 'the future-day refusal is submit-time — computeExpected is a preview for any day');

        $this->actingAs(salesperson($this->b1))->get(route('cash.closings.create'))->assertForbidden();
    });

    it('VIEW: the immutable snapshot + the resolution panel once resolved; the LIST scopes by branch and lets the admin filter', function () {
        $supervisor = supervisor($this->b1);
        $closing = app(CashClosingService::class)->submit($this->b1, $supervisor, now()->toDateString(), 25, 'counted');
        app(CashDiscrepancyService::class)->resolveClosing($closing->fresh(), $this->admin, 'excess_identified', 'An unrecorded sale — documented.');

        auth()->login($supervisor->fresh());

        Livewire::test(CashClosingView::class, ['closing' => $closing->fresh()])
            ->assertSee('25.00')
            ->assertSee('Investigated and resolved')
            ->assertSee('An unrecorded sale — documented.')
            ->assertSee('never changed by the resolution');

        Livewire::test(CashClosingList::class)
            ->assertViewHas('closings', fn ($page) => $page->total() === 1);

        // Another branch submits its own; the B1 supervisor still sees one.
        app(CashClosingService::class)->submit($this->b2, supervisor($this->b2), now()->toDateString(), 0);

        auth()->login($supervisor->fresh());

        Livewire::test(CashClosingList::class)->assertViewHas('closings', fn ($page) => $page->total() === 1);

        auth()->login(adminUser());

        Livewire::test(CashClosingList::class)
            ->assertViewHas('closings', fn ($page) => $page->total() === 2)
            ->set('branchFilter', (string) $this->b2->id)
            ->assertViewHas('closings', fn ($page) => $page->total() === 1);
    });
});

/*
|--------------------------------------------------------------------------
| Discrepancies — the queue + the two resolution screens
|--------------------------------------------------------------------------
*/

describe('discrepancies — the admin\'s queue and the explicit corrections', function () {
    it('the QUEUE lists the pending pair and links to both resolution screens', function () {
        [$handover] = cuifMismatched($this->ledger, $this->b1);
        $closing = app(CashClosingService::class)->submit($this->b1, supervisor($this->b1), now()->toDateString(), 0);

        auth()->login($this->admin);

        Livewire::test(CashDiscrepancyQueue::class)
            ->assertViewHas('closings', fn ($c) => $c->contains('id', $closing->id))
            ->assertViewHas('handovers', fn ($h) => $h->contains('id', $handover->id))
            ->assertSee(route('cash.discrepancies.closings.show', $closing))
            ->assertSee(route('cash.discrepancies.handovers.show', $handover))
            ->assertSee('never deducts anything on its own');
    });

    it('CLOSING RESOLVE: the day\'s ledger replay, the decision + mandatory notes, an EXPLICIT adjustment row — resolved + redirected', function () {
        $closing = app(CashClosingService::class)->submit($this->b1, supervisor($this->b1), now()->toDateString(), 0);
        $drawer = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->first();

        auth()->login($this->admin);

        Livewire::test(CashClosingResolve::class, ['closing' => $closing])
            ->assertViewHas('replay', fn ($rows) => $rows->count() === 0, 'a bare day')
            ->call('addAdjustment')
            ->assertSet('adjustments', [['accountId' => '', 'amount' => '', 'reason' => '']])

            // A correction without a reason → the named refusal, nothing written.
            ->set('decision', 'counting_error')
            ->set('notes', 'Recounted with a second person')
            ->set('adjustments.0.accountId', (string) $drawer->id)
            ->set('adjustments.0.amount', '50')
            ->call('resolve')
            ->assertSet('errorMessage', fn ($m) => str_contains($m, 'carries no REASON'))

            // The reasoned correction → resolved, ONE adjustment row, redirected.
            ->set('adjustments.0.reason', 'The 50.00 was present in the drawer')
            ->call('resolve')
            ->assertRedirect(route('cash.closings.show', $closing));

        expect($closing->fresh()->status)->toBe('resolved')
            ->and(CashTransaction::where('transaction_type', 'adjustment')->where('reference_id', $closing->id)->count())->toBe(1)
            ->and((float) $drawer->fresh()->current_balance)->toBe(50.0);
    });

    it('HANDOVER RESOLVE: shortage accepted with the explicit residue debit on the salesperson\'s account', function () {
        [$handover, $salesperson] = cuifMismatched($this->ledger, $this->b1);
        $salespersonAccount = CashAccount::where('account_type', 'salesperson')->where('user_id', $salesperson->id)->first();

        auth()->login($this->admin);

        Livewire::test(CashHandoverResolve::class, ['handover' => $handover])
            ->assertSee('50.00')
            ->assertViewHas('accountOptions', fn ($options) => collect($options)->contains('id', (int) $salespersonAccount->id))
            ->set('decision', 'shortage_accepted')
            ->set('notes', 'The 50.00 was lost from the till')
            ->call('addAdjustment')
            ->set('adjustments.0.accountId', (string) $salespersonAccount->id)
            ->set('adjustments.0.amount', '-50')
            ->set('adjustments.0.reason', 'Shortage accepted')
            ->call('resolve')
            ->assertRedirect(route('cash.handovers.show', $handover));

        expect($handover->fresh()->status)->toBe('resolved')
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(0.0);
    });
});

/*
|--------------------------------------------------------------------------
| Accounts & ledger
|--------------------------------------------------------------------------
*/

describe('accounts & ledger — the browser and the opening-balance action', function () {
    it('BROWSER: the branch summary (drawer, residue, the salespeople); the opening-balance action is the admin\'s and demands a reason', function () {
        cuifFund($this->ledger, $this->salesperson, 300);
        $drawer = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->first();

        auth()->login($this->supervisor->fresh());

        Livewire::test(CashAccountBrowser::class)
            ->assertViewHas('summary', fn ($s) => (float) $s['not_yet_handed_over'] === 300.0 && $s['salesperson_accounts']->count() === 1)
            ->call('openOpeningForm')
            ->assertForbidden();

        auth()->login($this->admin);

        $component = Livewire::test(CashAccountBrowser::class)
            ->call('openOpeningForm')
            ->assertSet('openingFormOpen', true)
            ->set('openingAccountId', (string) $drawer->id)
            ->set('openingAmount', '5000')
            ->set('openingReason', '   ')
            ->call('postOpeningBalance')
            ->assertHasErrors(['openingReason']);

        expect(CashTransaction::where('transaction_type', 'opening_balance')->count())->toBe(1, 'only the fixture funding — nothing posted yet');

        $component->set('openingReason', 'Opening float for the till')
            ->call('postOpeningBalance')
            ->assertSet('openingFormOpen', false);

        $row = CashTransaction::where('transaction_type', 'opening_balance')->where('cash_account_id', $drawer->id)->first();

        expect($row)->not->toBeNull()
            ->and((float) $row->amount)->toBe(5000.0)
            ->and((int) $row->performed_by)->toBe((int) $this->admin->id)
            ->and((float) $drawer->fresh()->current_balance)->toBe(5000.0)
            ->and(AuditLog::where('action', 'cash.account.opening_balance')->count())->toBe(1);
    });

    it('LEDGER: the rows in order with the running balance; the ?date= preset and the type filter narrow the view', function () {
        $account = cuifFund($this->ledger, $this->salesperson, 300);
        DB::transaction(fn () => $this->ledger->post($account, 'handover_out', -100, 'cash_handover', 1, $this->admin, 'handover'));

        auth()->login($this->salesperson->fresh());

        Livewire::withQueryParams(['date' => now()->toDateString()])
            ->test(CashLedgerView::class, ['account' => $account])
            ->assertSet('dateFrom', now()->toDateString())
            ->assertViewHas('rows', fn ($page) => $page->total() === 2)
            ->assertSee('opening_balance')
            ->assertSee('handover_out')
            ->assertSee('200.00', 'the running balance after the second row')
            ->set('typeFilter', 'handover_out')
            ->assertViewHas('rows', fn ($page) => $page->total() === 1)
            ->set('dateFrom', now()->subWeek()->toDateString())
            ->set('dateTo', now()->subWeek()->toDateString())
            ->assertViewHas('rows', fn ($page) => $page->total() === 0, 'a window with no rows');

        auth()->login(salesperson($this->b1));

        Livewire::test(CashLedgerView::class, ['account' => $account])->assertForbidden();
    });
});

/*
|--------------------------------------------------------------------------
| Structural checks — kit adoption, balance, the off-brand sweep, the sweep
|--------------------------------------------------------------------------
*/

function cuifCashViews(): array
{
    return collect(glob(resource_path('views/livewire/cash/**/*.blade.php')))->sortBy(fn ($p) => $p)->values()->all();
}

function cuifKitComponents(): array
{
    $names = [];

    foreach (glob(resource_path('views/components/ui/*.blade.php')) as $file) {
        $names[] = basename($file, '.blade.php');
    }

    foreach (glob(resource_path('views/components/ui/*/*.blade.php')) as $file) {
        $names[] = basename(dirname($file)).'.'.basename($file, '.blade.php');
    }

    return $names;
}

describe('structural checks — kit + hygiene', function () {
    it('every x-ui component used on the cash screens resolves to a kit file', function () {
        $kit = cuifKitComponents();

        foreach (cuifCashViews() as $view) {
            preg_match_all('/<x-ui\.([a-z.-]+)/', file_get_contents($view), $matches);

            foreach ($matches[1] as $used) {
                expect(in_array($used, $kit, true))->toBeTrue(basename($view).' uses x-ui.'.$used);
            }
        }

        // And the screens really are on the kit (not raw HTML forms).
        $create = file_get_contents(resource_path('views/livewire/cash/handovers/create.blade.php'));

        expect($create)->toContain('<x-ui.field')->toContain('<x-ui.input')->toContain('<x-ui.confirm');
    });

    it('directives are balanced on every cash view', function () {
        foreach (cuifCashViews() as $view) {
            $source = file_get_contents($view);

            foreach (['@if' => '@endif', '@foreach' => '@endforeach', '@forelse' => '@endforelse', '@php' => '@endphp'] as $open => $close) {
                expect(substr_count($source, $open))->toBe(substr_count($source, $close), basename($view)." {$open}/{$close}");
            }
        }
    });

    it('no off-brand colors, no native onclick, no wire:confirm on the cash screens', function () {
        foreach (cuifCashViews() as $view) {
            $source = file_get_contents($view);

            expect(preg_match('/(indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]/', $source))->toBe(0, basename($view).' off-brand color')
                ->and(preg_match('/\bonclick\s*=/', $source))->toBe(0, basename($view).' native onclick')
                ->and(str_contains($source, 'wire:confirm'))->toBeFalse(basename($view).' wire:confirm');
        }
    });

    it('no supplier or purchase-cost string reaches any cash screen (the sensitive-data sweep)', function () {
        foreach (cuifCashViews() as $view) {
            $source = file_get_contents($view);

            expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', $source))->toBe(0, basename($view).' mentions supplier/cost data');
        }
    });

    it('the red line is rendered as COPY, never as a deduction affordance: no "deduct" action exists on the resolution screens', function () {
        foreach ([CashClosingResolve::class, CashHandoverResolve::class] as $component) {
            $methods = collect((new ReflectionClass($component))->getMethods(ReflectionMethod::IS_PUBLIC))->map(fn ($m) => $m->name)->all();

            expect($methods)->not->toContain('deduct')->not->toContain('deductFromSalesperson');
        }

        $resolveView = file_get_contents(resource_path('views/livewire/cash/discrepancies/closing-resolve.blade.php'));

        expect($resolveView)->toContain('nothing is deducted automatically');
    });
});
