<?php

/*
|--------------------------------------------------------------------------
| Session 7.1 — the token amendment + the three stock-control policies:
| the five-role matrix
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.1 acceptance criterion 3 + §3.5/§3.6. FOUR new tokens
| (stock_count.count / stock_count.submit / garment.missing.report /
| garment.recovery.submit) and ONE seeder drift correction
| (online_supervisor's stock_count.initiate/freeze — docs/05 §4 always
| granted them; the Phase 1 seeder didn't — the 7.1 correction, the 5.7
| precedent), amended openly: token list + docs/05 rows + grants + THIS
| matrix in the same commit.
|
| Asserted per docs/25 §3.5 (Yes = 200, No = 403 once the routes exist —
| the policy is the route gate; the matrix test is the contract the 7.8
| UI session builds on):
|
|  Token grants (docs/05 §4 as amended):
|    main_branch_admin   — everything (Permission::all());
|    branch_supervisor   — initiate, freeze, count, submit, missing.report,
|                          recovery.submit (own branch);
|    salesperson         — count, missing.report (counting staff, NOT
|                          initiate — docs/25 §3.6's rationale);
|    online_team         — count, missing.report (online channel);
|    online_supervisor   — initiate, freeze (THE DRIFT CORRECTION), count,
|                          submit, missing.report, recovery.submit.
|
|  Policies:
|    StockCountPolicy      initiate/freeze (branch rule) · count (all
|                          five) · submit (admin/supervisor/online
|                          supervisor) · approve (admin ONLY) ·
|                          viewAny/view (derived read surface,
|                          branch-scoped data);
|    StockAdjustmentPolicy propose (rides stock_count.submit) ·
|                          recoveryReport (supervisor+) · misplacedReport
|                          (ALL five — "a valid barcode proves identity,
|                          not authority") · approve (admin ONLY) ·
|                          viewAny/view;
|    TransferDiscrepancyPolicy investigate (stock_count.initiate OR
|                          inventory.adjust.approve) · resolve (admin
|                          ONLY) · view — branch-scoped by the RECEIVING
|                          branch (transfer_request.to_branch_id).
|
| transfer_discrepancies has NO factory (the Phase 3 shape) — the fixture
| inserts the row raw against a TransferRequestFactory request.
*/

use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Policies\StockAdjustmentPolicy;
use App\Modules\StockCount\Policies\StockCountPolicy;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Policies\TransferDiscrepancyPolicy;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->main = Branch::where('code', 'M')->first();
    $this->other = Branch::where('code', 'B1')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();

    $this->policy = new StockCountPolicy;
    $this->adjustmentPolicy = new StockAdjustmentPolicy;
    $this->discrepancyPolicy = new TransferDiscrepancyPolicy;
});

/** A count document at a branch, with a line (no flow service exists — 7.2). */
function pcmCount(Branch $branch, string $status = StockCount::STATUS_SUBMITTED): StockCount
{
    $initiator = adminUser();

    $count = StockCount::create([
        'count_number' => 'CNT-P-'.fake()->unique()->numberBetween(10000, 99999),
        'branch_id' => $branch->id,
        'scope_type' => StockCount::SCOPE_FULL,
        'freeze_type' => StockCount::FREEZE_NONE,
        'status' => $status,
        'initiated_by' => $initiator->id,
        'created_at' => now(),
    ]);

    $garment = Garment::factory()->available()->atBranch($branch)->create();
    StockCountLine::create([
        'stock_count_id' => $count->id,
        'garment_id' => $garment->id,
        'expected_status' => Garment::STATUS_AVAILABLE,
        'expected_branch_id' => $branch->id,
        'discrepancy_type' => StockCountLine::DISCREPANCY_NONE,
        'was_found' => false,
        'created_at' => now(),
    ]);

    return $count->fresh();
}

/** An adjustment row (out-of-count pending by default — the proposal shape). */
function pcmAdjustment(?Branch $branch, array $overrides = []): StockAdjustment
{
    $garment = Garment::factory()->available()->create();
    $submitter = $branch ? supervisor($branch) : adminUser();

    return StockAdjustment::create(array_merge([
        'garment_id' => $garment->id,
        'adjustment_type' => StockAdjustment::TYPE_STATUS_CHANGE,
        'from_status' => Garment::STATUS_AVAILABLE,
        'to_status' => Garment::STATUS_CLEARANCE,
        'from_branch_id' => $branch?->id,
        'reason' => 'matrix fixture',
        'submitted_by' => $submitter->id,
        'status' => StockAdjustment::STATUS_PENDING,
        'created_at' => now(),
    ], $overrides));
}

/** A raw transfer_discrepancies row at a receiving branch (no factory — Phase 3 shape). */
function pcmDiscrepancy(Branch $receivingBranch): TransferDiscrepancy
{
    $request = TransferRequest::factory()->to($receivingBranch)->create();
    $id = (int) DB::table('transfer_discrepancies')->insertGetId([
        'transfer_request_id' => $request->id,
        'discrepancy_type' => TransferDiscrepancy::TYPE_SHORTAGE,
        'reason' => 'matrix fixture — two garments short at receiving',
        'missing_garment_ids' => json_encode([]),
        'excess_garment_ids' => json_encode([]),
        'status' => TransferDiscrepancy::STATUS_OPEN,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return TransferDiscrepancy::query()->findOrFail($id);
}

/** The five actors, keyed for the matrix loops (branch-bound roles bind to $main). */
function pcmActors(Branch $main): array
{
    return [
        'main_branch_admin' => fn () => adminUser(),
        'branch_supervisor' => fn () => supervisor($main),
        'salesperson' => fn () => salesperson($main),
        'online_team' => fn () => onlineTeamMember(),
        'online_supervisor' => fn () => onlineSupervisor(),
    ];
}

/*
|--------------------------------------------------------------------------
| The 7.1 token amendment — tokens + grants
|--------------------------------------------------------------------------
*/

describe('the 7.1 token amendment (docs/25 §3.6)', function () {
    it('declares the FOUR new tokens with their module bindings', function () {
        foreach ([
            'stock_count.count' => 'stock_count',
            'stock_count.submit' => 'stock_count',
            'garment.missing.report' => 'inventory',
            'garment.recovery.submit' => 'inventory',
        ] as $token => $module) {
            $permission = DB::table('permissions')->where('name', $token)->first();
            expect($permission)->not->toBeNull("token {$token} must be declared")
                ->and($permission->module)->toBe($module, "token {$token} module binding");
        }
    });

    it('grants the branch supervisor all four new tokens', function () {
        $supervisor = supervisor($this->main);
        foreach (['stock_count.count', 'stock_count.submit', 'garment.missing.report', 'garment.recovery.submit'] as $token) {
            expect($supervisor->can($token))->toBeTrue("supervisor holds {$token}");
        }
    });

    it('grants the salesperson counting + misplaced reporting but NOT initiation or submission', function () {
        $salesperson = salesperson($this->main);
        expect($salesperson->can('stock_count.count'))->toBeTrue()
            ->and($salesperson->can('garment.missing.report'))->toBeTrue()
            ->and($salesperson->can('stock_count.initiate'))->toBeFalse('a salesperson counts but must not initiate')
            ->and($salesperson->can('stock_count.submit'))->toBeFalse()
            ->and($salesperson->can('garment.recovery.submit'))->toBeFalse();
    });

    it('grants the online team counting + misplaced reporting (the channel)', function () {
        $team = onlineTeamMember();
        expect($team->can('stock_count.count'))->toBeTrue()
            ->and($team->can('garment.missing.report'))->toBeTrue()
            ->and($team->can('stock_count.initiate'))->toBeFalse()
            ->and($team->can('stock_count.submit'))->toBeFalse()
            ->and($team->can('garment.recovery.submit'))->toBeFalse();
    });

    it('carries the SEEDER DRIFT CORRECTION — the online supervisor now holds stock_count.initiate and freeze (docs/05 §4 always said Yes)', function () {
        $supervisor = onlineSupervisor();
        foreach (['stock_count.initiate', 'stock_count.freeze', 'stock_count.count', 'stock_count.submit', 'garment.missing.report', 'garment.recovery.submit'] as $token) {
            expect($supervisor->can($token))->toBeTrue("online supervisor holds {$token} (the 7.1 correction)");
        }
    });

    it('keeps the admin holding everything (Permission::all)', function () {
        $admin = adminUser();
        foreach (['stock_count.initiate', 'stock_count.freeze', 'stock_count.count', 'stock_count.submit', 'garment.missing.report', 'garment.recovery.submit', 'inventory.adjust.approve'] as $token) {
            expect($admin->can($token))->toBeTrue("admin holds {$token}");
        }
    });

    it('keeps inventory.adjust.approve out of every non-admin hand (the WF-19 authority)', function () {
        expect(supervisor($this->main)->can('inventory.adjust.approve'))->toBeFalse()
            ->and(salesperson($this->main)->can('inventory.adjust.approve'))->toBeFalse()
            ->and(onlineTeamMember()->can('inventory.adjust.approve'))->toBeFalse()
            ->and(onlineSupervisor()->can('inventory.adjust.approve'))->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| StockCountPolicy — the five-role matrix
|--------------------------------------------------------------------------
*/

describe('StockCountPolicy matrix', function () {
    it('initiate/freeze: admin + supervisor (own) + online supervisor (channel); NOT salesperson/online team', function () {
        foreach (['initiate', 'freeze'] as $method) {
            foreach (pcmActors($this->main) as $role => $make) {
                $user = $make();
                expect($this->policy->{$method}($user, $this->main))->toBe(
                    in_array($role, ['main_branch_admin', 'branch_supervisor'], true),
                    "{$role} {$method} at a physical branch"
                );
            }
            // The online supervisor acts on the CHANNEL; a supervisor does not.
            expect($this->policy->{$method}(onlineSupervisor(), $this->channel))->toBeTrue('online supervisor at the channel')
                ->and($this->policy->{$method}(supervisor($this->main), $this->channel))->toBeFalse('a physical supervisor never acts on the channel')
                ->and($this->policy->{$method}(salesperson($this->main), $this->other))->toBeFalse('not your branch');
        }
    });

    it('count: ALL FIVE roles on their own scope (counting staff on the floor)', function () {
        $count = pcmCount($this->main);
        $channelCount = pcmCount($this->channel);

        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $target = $role === 'online_team' || $role === 'online_supervisor' ? $channelCount : $count;
            expect($this->policy->count($user, $target))->toBeTrue("{$role} counts at their scope");
        }
    });

    it('count: branch-scoped — a salesperson cannot count another branch\'s sheet', function () {
        $otherCount = pcmCount($this->other);
        expect($this->policy->count(salesperson($this->main), $otherCount))->toBeFalse()
            ->and($this->policy->count(supervisor($this->main), $otherCount))->toBeFalse()
            ->and($this->policy->count(adminUser(), $otherCount))->toBeTrue('the admin any branch');
    });

    it('submit: admin + supervisor (own) + online supervisor (channel); NOT salesperson/online team', function () {
        $count = pcmCount($this->main);
        $channelCount = pcmCount($this->channel);

        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $target = $role === 'online_team' || $role === 'online_supervisor' ? $channelCount : $count;
            expect($this->policy->submit($user, $target))->toBe(
                in_array($role, ['main_branch_admin', 'branch_supervisor', 'online_supervisor'], true),
                "{$role} submits"
            );
        }
    });

    it('approve: the Main Branch Admin ONLY (the whole-count decision)', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->policy->approve($make()))->toBe($role === 'main_branch_admin', "{$role} approves the count");
        }
    });

    it('viewAny: every role holds at least one count-side token now', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->policy->viewAny($make()))->toBeTrue("{$role} views counts");
        }
    });

    it('view: token surface + branch-scoped data (the admin everything, others their scope)', function () {
        $count = pcmCount($this->main);
        $channelCount = pcmCount($this->channel);

        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $target = $role === 'online_team' || $role === 'online_supervisor' ? $channelCount : $count;
            expect($this->policy->view($user, $target)->allowed())->toBeTrue("{$role} views their own scope");
        }
        expect($this->policy->view(supervisor($this->main), $channelCount)->allowed())->toBeFalse('a physical supervisor never sees the channel\'s count');
        expect($this->policy->view(adminUser(), $channelCount)->allowed())->toBeTrue('the admin sees everything');
    });
});

/*
|--------------------------------------------------------------------------
| StockAdjustmentPolicy — the five-role matrix
|--------------------------------------------------------------------------
*/

describe('StockAdjustmentPolicy matrix', function () {
    it('propose: rides stock_count.submit — admin + supervisor (own) + online supervisor (channel)', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $adjustment = pcmAdjustment($role === 'online_team' || $role === 'online_supervisor' ? $this->channel : $this->main);
            expect($this->adjustmentPolicy->propose($user, $adjustment))->toBe(
                in_array($role, ['main_branch_admin', 'branch_supervisor', 'online_supervisor'], true),
                "{$role} proposes a count-driven adjustment"
            );
        }
    });

    it('recoveryReport: admin + supervisor (own) + online supervisor (channel); NOT salesperson/online team', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $adjustment = pcmAdjustment($role === 'online_team' || $role === 'online_supervisor' ? $this->channel : $this->main, [
                'adjustment_type' => StockAdjustment::TYPE_RESTORE,
            ]);
            expect($this->adjustmentPolicy->recoveryReport($user, $adjustment))->toBe(
                in_array($role, ['main_branch_admin', 'branch_supervisor', 'online_supervisor'], true),
                "{$role} files a recovery report"
            );
        }
    });

    it('misplacedReport: ALL FIVE roles — a valid barcode proves identity, not authority', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->adjustmentPolicy->misplacedReport($make()))->toBeTrue("{$role} reports a misplaced garment");
        }
    });

    it('approve: the Main Branch Admin ONLY (the ONLY stock_adjustment/recovery movement authority)', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->adjustmentPolicy->approve($make()))->toBe($role === 'main_branch_admin', "{$role} approves adjustments");
        }
    });

    it('viewAny: every role holds at least one adjustment-side token now', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->adjustmentPolicy->viewAny($make()))->toBeTrue("{$role} views adjustments");
        }
    });

    it('view: token surface + branch-scoped data', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $adjustment = pcmAdjustment($role === 'online_team' || $role === 'online_supervisor' ? $this->channel : $this->main);
            expect($this->adjustmentPolicy->view($user, $adjustment)->allowed())->toBeTrue("{$role} views their own scope");
        }
        expect($this->adjustmentPolicy->view(supervisor($this->main), pcmAdjustment($this->other))->allowed())->toBeFalse('not your branch');
        expect($this->adjustmentPolicy->view(adminUser(), pcmAdjustment($this->other))->allowed())->toBeTrue('the admin any branch');
    });
});

/*
|--------------------------------------------------------------------------
| TransferDiscrepancyPolicy — the Phase 3 hand-off's resolution surface
|--------------------------------------------------------------------------
*/

describe('TransferDiscrepancyPolicy matrix', function () {
    it('investigate: stock_count.initiate OR inventory.adjust.approve — admin + supervisor + online supervisor, at the RECEIVING branch', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            $user = $make();
            $receiving = $role === 'online_team' || $role === 'online_supervisor' ? $this->channel : $this->main;
            $discrepancy = pcmDiscrepancy($receiving);
            expect($this->discrepancyPolicy->investigate($user, $discrepancy))->toBe(
                in_array($role, ['main_branch_admin', 'branch_supervisor', 'online_supervisor'], true),
                "{$role} investigates at the receiving branch"
            );
        }
    });

    it('resolve: the Main Branch Admin ONLY (the disposition authority)', function () {
        $discrepancy = pcmDiscrepancy($this->main);
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->discrepancyPolicy->resolve($make(), $discrepancy))->toBe($role === 'main_branch_admin', "{$role} resolves");
        }
    });

    it('view: the investigate surface implies view, branch-scoped by the receiving branch', function () {
        $own = pcmDiscrepancy($this->main);
        $other = pcmDiscrepancy($this->other);

        expect($this->discrepancyPolicy->view(supervisor($this->main), $own)->allowed())->toBeTrue()
            ->and($this->discrepancyPolicy->view(supervisor($this->main), $other)->allowed())->toBeFalse('not your branch')
            ->and($this->discrepancyPolicy->view(adminUser(), $other)->allowed())->toBeTrue('the admin any branch')
            ->and($this->discrepancyPolicy->view(salesperson($this->main), $own)->allowed())->toBeFalse('no investigate token — no view');
    });

    it('viewAny: supervisor+ (the investigate token holders)', function () {
        foreach (pcmActors($this->main) as $role => $make) {
            expect($this->discrepancyPolicy->viewAny($make()))->toBe(
                in_array($role, ['main_branch_admin', 'branch_supervisor', 'online_supervisor'], true),
                "{$role} lists discrepancies"
            );
        }
    });
});
