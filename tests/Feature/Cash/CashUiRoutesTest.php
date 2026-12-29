<?php

/*

|--------------------------------------------------------------------------
| Session 6.7 — Cash UI I: the five-role route matrices + the cross-visibility
|--------------------------------------------------------------------------
|
| docs/23 §Session 6.7 acceptance criterion 1: "All four surfaces live,
| routed, policy-gated (the 5-role route matrix tested: 200/403 per §3.5)"
| + deliverable 1's cross-visibility rule (a salesperson sees ONLY their
| own rows; a supervisor sees their branch's; a 403 wall between branches).
|
| Every route is hit as every role (the CourierSettlementTest matrix
| pattern); the document routes (show / ledger) are hit against fixtures
| the actor may and may NOT see. The sidebar's Cash group is asserted per
| role (the @can gates).
|
| Helpers are cuir-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->online = Branch::where('is_online_channel', true)->first();

    // The fixture pair: a MISMATCHED handover at B1 and a B1 closing with a
    // discrepancy (through the real services).
    $this->salesperson = salesperson($this->b1);
    $this->supervisor = supervisor($this->b1);

    $account = DB::transaction(fn () => app(CashLedgerService::class)->resolveSalespersonAccount($this->salesperson));
    DB::transaction(fn () => app(CashLedgerService::class)->post($account, 'opening_balance', 500, null, null, adminUser(), 'cuir fixture'));
    $handover = app(CashHandoverService::class)->initiate($this->salesperson->fresh(), $this->supervisor->fresh(), 500);
    [$this->handover] = app(CashHandoverService::class)->receive($handover->fresh(), $this->supervisor->fresh(), 450, 'counted short');

    $this->salespersonAccount = $account->fresh();
    $this->branchAccount = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->firstOrFail();
    $this->otherBranchAccount = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b2->id)->firstOrFail();

    $this->closing = app(CashClosingService::class)->submit($this->b1, $this->supervisor->fresh(), now()->toDateString(), 0, 'cuir fixture');
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/** Hit a route as an actor; log out afterwards. */
function cuirStatus(callable $actorFactory, string $route, array $params = []): int
{
    auth()->login($actorFactory());
    $status = test()->get(route($route, $params))->status();
    auth()->logout();

    return $status;
}

/*
|--------------------------------------------------------------------------
| The matrices
|--------------------------------------------------------------------------
*/

describe('the five-role route matrix (docs/23 §3.5)', function () {
    it('HANDOVERS: index for initiate/receive holders (salesperson, supervisor, online supervisor, admin); create for initiate holders only; online team refused everywhere', function () {
        $routes = [
            'cash.handovers.index' => ['salesperson' => 200, 'supervisor' => 200, 'online supervisor' => 200, 'admin' => 200, 'online team' => 403],
            'cash.handovers.create' => ['salesperson' => 200, 'supervisor' => 200, 'online supervisor' => 403, 'admin' => 200, 'online team' => 403],
        ];

        $factories = [
            'salesperson' => fn () => salesperson(test()->b1),
            'supervisor' => fn () => supervisor(test()->b1),
            'online supervisor' => fn () => onlineSupervisor(),
            'admin' => fn () => adminUser(),
            'online team' => fn () => onlineTeamMember(),
        ];

        foreach ($routes as $route => $expectations) {
            foreach ($expectations as $role => $expected) {
                expect(cuirStatus($factories[$role], $route))->toBe($expected, "{$route} as {$role}");
            }
        }
    });

    it('CLOSINGS: index + create for cash.closing.submit holders (supervisor, online supervisor, admin); salesperson + online team refused', function () {
        $routes = ['cash.closings.index', 'cash.closings.create'];
        $allowed = ['supervisor' => fn () => supervisor(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'admin' => fn () => adminUser()];
        $refused = ['salesperson' => fn () => salesperson(test()->b1), 'online team' => fn () => onlineTeamMember()];

        foreach ($routes as $route) {
            foreach ($allowed as $role => $factory) {
                expect(cuirStatus($factory, $route))->toBe(200, "{$route} as {$role}");
            }

            foreach ($refused as $role => $factory) {
                expect(cuirStatus($factory, $route))->toBe(403, "{$route} as {$role}");
            }
        }
    });

    it('DISCREPANCIES: the queue + both resolution screens are the admin\'s alone — every other role 403', function () {
        $routes = [
            'cash.discrepancies.index' => [],
            'cash.discrepancies.closings.show' => ['closing' => test()->closing->id],
            'cash.discrepancies.handovers.show' => ['handover' => test()->handover->id],
        ];
        $refused = ['supervisor' => fn () => supervisor(test()->b1), 'salesperson' => fn () => salesperson(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'online team' => fn () => onlineTeamMember()];

        foreach ($routes as $route => $params) {
            expect(cuirStatus(fn () => adminUser(), $route, $params))->toBe(200, "{$route} as admin");

            foreach ($refused as $role => $factory) {
                expect(cuirStatus($factory, $route, $params))->toBe(403, "{$route} as {$role}");
            }
        }
    });

    it('ACCOUNTS: the browser for supervisor+ (closing.submit OR handover.receive); salesperson + online team refused', function () {
        foreach (['supervisor' => fn () => supervisor(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'admin' => fn () => adminUser()] as $role => $factory) {
            expect(cuirStatus($factory, 'cash.accounts.index'))->toBe(200, "cash.accounts.index as {$role}");
        }

        foreach (['salesperson' => fn () => salesperson(test()->b1), 'online team' => fn () => onlineTeamMember()] as $role => $factory) {
            expect(cuirStatus($factory, 'cash.accounts.index'))->toBe(403, "cash.accounts.index as {$role}");
        }
    });
});

describe('the cross-visibility wall (docs/23 §Session 6.7 deliverable 1)', function () {
    it('a handover is visible to its two participants, a supervisor of ITS branch, and the admin — never to another salesperson or another branch\'s supervisor', function () {
        $route = 'cash.handovers.show';
        $params = ['handover' => test()->handover->id];

        expect(cuirStatus(fn () => test()->salesperson->fresh(), $route, $params))->toBe(200, 'the handing salesperson')
            ->and(cuirStatus(fn () => test()->supervisor->fresh(), $route, $params))->toBe(200, 'the addressed receiver')
            ->and(cuirStatus(fn () => supervisor(test()->b1), $route, $params))->toBe(200, 'another supervisor of the SAME branch')
            ->and(cuirStatus(fn () => adminUser(), $route, $params))->toBe(200, 'the admin')
            ->and(cuirStatus(fn () => salesperson(test()->b1), $route, $params))->toBe(403, 'another salesperson of the same branch')
            ->and(cuirStatus(fn () => supervisor(test()->b2), $route, $params))->toBe(403, 'another branch\'s supervisor')
            ->and(cuirStatus(fn () => onlineSupervisor(), $route, $params))->toBe(403, 'the online supervisor');
    });

    it('a closing is visible to its branch\'s supervisor and the admin — never to another branch\'s supervisor or a salesperson', function () {
        $route = 'cash.closings.show';
        $params = ['closing' => test()->closing->id];

        expect(cuirStatus(fn () => test()->supervisor->fresh(), $route, $params))->toBe(200)
            ->and(cuirStatus(fn () => adminUser(), $route, $params))->toBe(200)
            ->and(cuirStatus(fn () => supervisor(test()->b2), $route, $params))->toBe(403)
            ->and(cuirStatus(fn () => salesperson(test()->b1), $route, $params))->toBe(403);
    });

    it('an account ledger is visible to its OWN salesperson, a supervisor of the account\'s branch, and the admin — never across branches', function () {
        $route = 'cash.accounts.ledger';
        $own = ['account' => test()->salespersonAccount->id];
        $drawer = ['account' => test()->branchAccount->id];
        $otherDrawer = ['account' => test()->otherBranchAccount->id];

        expect(cuirStatus(fn () => test()->salesperson->fresh(), $route, $own))->toBe(200, 'the salesperson\'s OWN account (the balance surface)')

            ->and(cuirStatus(fn () => test()->supervisor->fresh(), $route, $own))->toBe(200, 'the branch supervisor sees the branch\'s salesperson accounts')
            ->and(cuirStatus(fn () => test()->supervisor->fresh(), $route, $drawer))->toBe(200, 'the branch drawer')
            ->and(cuirStatus(fn () => adminUser(), $route, $otherDrawer))->toBe(200, 'the admin sees every drawer')

            ->and(cuirStatus(fn () => salesperson(test()->b1), $route, $own))->toBe(403, 'another salesperson')
            ->and(cuirStatus(fn () => test()->supervisor->fresh(), $route, $otherDrawer))->toBe(403, 'another branch\'s drawer');
    });
});

describe('the sidebar — the Cash group is gated per role', function () {
    it('shows the items each role may reach', function () {
        auth()->login(salesperson($this->b1));
        $page = $this->get(route('cash.handovers.index'));
        // The items are named by what the user DOES (the owner's report,
        // 2026-12-29: hand-over and closing "seem confusing") — the sidebar
        // reads "Hand over cash" and "Close the day".
        $page->assertSee('Hand over cash')->assertDontSee('Cash Discrepancies')->assertDontSee('Close the day')->assertDontSee('Cash Accounts & Ledger');
        auth()->logout();

        auth()->login($this->supervisor->fresh());
        $page = $this->get(route('cash.handovers.index'));
        $page->assertSee('Hand over cash')->assertSee('Close the day')->assertSee('Cash Accounts & Ledger')->assertDontSee('Cash Discrepancies');
        auth()->logout();

        auth()->login(adminUser());
        $page = $this->get(route('cash.discrepancies.index'));
        $page->assertSee('Cash Discrepancies')->assertSee('Cash Accounts & Ledger');
        auth()->logout();
    });
});
