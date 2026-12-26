<?php

/*

|--------------------------------------------------------------------------
| Session 6.3 — CashClosingService: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The closing is MONEY ADJACENT — its expected cash is a window over the
| ledger, and the submit is a double-submit-prone document write — so the
| concurrency proof is MANDATORY (docs/23 §Session 6.3 deliverable 3). Three
| races on the two-connection harness (the CashHandoverConcurrencyTest
| pattern — ConcurrencyTestCase deliberately has NO RefreshDatabase, so
| committed fixture rows are visible to both PDO sessions):
|
|   A. Closing-submit vs handover-complete on ONE branch — the in-flight
|      REAL CashHandoverService::receive() (alt connection: handover row +
|      BOTH account rows locked, the handover_in leg + mirrors uncommitted)
|      genuinely BLOCKS the submit (55P03) on the branch-account lock; after
|      it commits, the submit's window computation INCLUDES the handover_in
|      — the stored expected equals the ledger afterward (the window is
|      stable under concurrent postings — decision 5).
|
|   B. Closing-submit vs closing-submit, same branch + day — the in-flight
|      submit (alt connection: the account lock + the closing row +
|      the audit, uncommitted) blocks the competitor (55P03); after it
|      commits, the retry is refused by the FRIENDLY same-day guard —
|      exactly-one-winner: ONE closing row, ONE audit row, ONE event.
|
|   C. The UNIQUE(branch_id, closing_date) BACKSTOP under a real race — the
|      friendly guard can never see an uncommitted competitor, so a raw
|      in-flight row (alt connection, unique index entry reserved, account
|      lock NOT held) lets a SEPARATE-PROCESS submit (its own PDO sessions —
|      never a fork, which would share the parent's sockets) get all the way
|      to the INSERT, where it WAITS on the index entry; the parent commits
|      the winner only once pg_stat_activity shows the child waiting on a
|      Lock, and the child takes the 23505 — converted to the SAME named
|      refusal, naming the BACKSTOP as the layer that caught it. The
|      savepoint keeps the enclosing transaction usable for the winner
|      lookup; the child's audit rolled back with it.
|
| Helpers are cnc-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Events\CashClosingSubmitted;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

const CNC_LOCK_TIMEOUT_MS = 300;

const CNC_DAY = '2026-12-20';

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');
});

afterEach(function () {
    $alt = cncAltConnection();

    if ($alt->transactionLevel() > 0) {
        try {
            $alt->rollBack();
        } catch (Throwable) {
            // already closed — nothing to release
        }
    }

    config(['database.default' => 'pgsql']);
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

function cncAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

function cncPhysicalBranch(): Branch
{
    return Branch::where('code', 'B1')->firstOrFail();
}

function cncBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', $branch->id)
        ->firstOrFail();
}

/** A committed supervisor of the branch (the closing's authorized actor). */
function cncSupervisor(Branch $branch): User
{
    $user = User::factory()->forBranch($branch)->create();
    $user->assignRole('branch_supervisor');

    return $user->fresh();
}

/** Fund an account the honest way — an opening_balance row + mirror, via the REAL service. */
function cncFund(CashLedgerService $ledger, CashAccount $account, float $amount): void
{
    DB::transaction(fn () => $ledger->post(
        $account,
        CashTransaction::TYPE_OPENING_BALANCE,
        $amount,
        null,
        null,
        User::factory()->create(),
        'concurrency fixture'
    ));

    $account->refresh();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function cncLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/**
 * A committed PENDING handover against a funded salesperson (400 opening,
 * 400 entered) — the real initiate, committed, ready to be received.
 *
 * @return array{0: CashHandover, 1: CashAccount, 2: CashAccount, 3: User, 4: User, 5: User}
 */
function cncPendingHandover(CashHandoverService $handovers, CashLedgerService $ledger, float $opening, float $entered): array
{
    $branch = cncPhysicalBranch();
    $salesperson = User::factory()->forBranch($branch)->create();
    $receiver = User::factory()->forBranch($branch)->create();

    $salespersonAccount = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));
    cncFund($ledger, $salespersonAccount, $opening);

    $handover = $handovers->initiate($salesperson->fresh(), $receiver->fresh(), $entered);

    return [$handover->fresh(), $salespersonAccount->fresh(), cncBranchAccount($branch), $salesperson->fresh(), $receiver->fresh(), cncSupervisor($branch)];
}

/*
|--------------------------------------------------------------------------
| A. Closing-submit vs handover-complete on one branch — a stable window
|--------------------------------------------------------------------------
*/

describe('race A — closing-submit vs an in-flight REAL handover receive on one branch', function () {
    it('blocks the submit on the branch-account lock (55P03); after the receive commits the window INCLUDES the handover_in — stored expected == the ledger afterward', function () {
        $service = app(CashClosingService::class);
        $handovers = app(CashHandoverService::class);
        [$handover, $salespersonAccount, $branchAccount, , $receiver, $supervisor] = cncPendingHandover($handovers, app(CashLedgerService::class), 400, 400);
        $branch = cncPhysicalBranch();
        $today = now()->toDateString();
        $alt = cncAltConnection();

        // The in-flight RECEIVE on the alt connection — the REAL
        // CashHandoverService::receive() (handover row + BOTH account rows
        // locked, two legs + mirrors + status, all uncommitted inside the
        // alt transaction).
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CNC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        [$inFlight] = $handovers->receive($handover->fresh(), $receiver, 400);

        config(['database.default' => 'pgsql']);

        expect($inFlight->status)->toBe('matched');

        // The submit on the DEFAULT connection: no document row to lock
        // first — the CLOSING ACCOUNT lock BLOCKS on the alt's uncommitted
        // account-row lock (bounded lock_timeout → 55P03).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CNC_LOCK_TIMEOUT_MS."ms'");
            $service->submit($branch, $supervisor, $today, 400);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight receive serialized the submit on the branch-account lock');

        expect(CashClosing::count())->toBe(0, 'the blocked submit wrote nothing');

        $alt->commit();

        // The retry computes the window AFTER the handover_in committed —
        // expected INCLUDES it; the stored number equals the ledger.
        $closing = $service->submit($branch, $supervisor, $today, 400);

        $afterward = $service->computeExpected($branch, $today);

        expect((float) $closing->expected_closing_cash)->toBe(400.0, 'opening 0 + the committed handover_in 400')
            ->and((float) $closing->opening_cash)->toBe(0.0)
            ->and((float) $closing->discrepancy)->toBe(0.0)
            ->and((float) $afterward['expected_closing_cash'])->toBe((float) $closing->expected_closing_cash, 'the stored expected matches the ledger afterward — the window was stable under contention')
            ->and((float) $closing->fresh()->expected_closing_cash)->toBe(400.0, 'immutable after the fact')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(400.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(cncLedgerSum($branchAccount->id), 'the mirror never drifts from the ledger');
    });
});

/*
|--------------------------------------------------------------------------
| B. Closing-submit vs closing-submit, same branch + day — exactly-one-winner
|--------------------------------------------------------------------------
*/

describe('race B — two closing-submits on one branch + day serialize on the account lock', function () {
    it('blocks the competitor mid-flight (55P03); the loser observes the winner — ONE row, ONE audit, ONE event', function () {
        $service = app(CashClosingService::class);
        $branch = cncPhysicalBranch();
        $supervisor = cncSupervisor($branch);
        $alt = cncAltConnection();

        // The in-flight submit on the alt connection — the REAL service
        // (the account lock + the closing row + the audit, uncommitted).
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CNC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        Event::fake([CashClosingSubmitted::class]);
        $winner = $service->submit($branch, $supervisor, CNC_DAY, 125, 'the in-flight winner');

        config(['database.default' => 'pgsql']);

        expect((float) $winner->counted_cash)->toBe(125.0);

        // The competing submit on the DEFAULT connection genuinely BLOCKS on
        // the branch-account row lock — the bounded lock_timeout converts
        // the wait into the 55P03 serialization failure (proof of lock-held).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CNC_LOCK_TIMEOUT_MS."ms'");
            $service->submit($branch, $supervisor, CNC_DAY, 999, 'the competitor');
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight submit genuinely serialized the competitor (55P03)');

        $alt->commit();

        // The retry loses on the FRIENDLY same-day guard — exactly-one-winner.
        try {
            $service->submit($branch, $supervisor, CNC_DAY, 999);
            $this->fail('the losing submit must be refused by the same-day guard');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('ALREADY submitted')
                ->toContain('same-day guard');
        }

        // The winner's truth: exactly ONE closing row (the alt's), ONE
        // audit row (the loser's audit rolled back with its transaction).
        $closings = CashClosing::query()->get();

        expect($closings)->toHaveCount(1, 'exactly one closing — never two')
            ->and((float) $closings->first()->counted_cash)->toBe(125.0, 'the WINNER\'s count, not the competitor\'s 999')
            ->and((int) $closings->first()->submitted_by)->toBe((int) $supervisor->id)
            ->and(AuditLog::where('action', 'cash.closing.submit')->count())->toBe(1, 'the loser\'s audit rolled back with its blocked transaction');

        Event::assertDispatchedTimes(CashClosingSubmitted::class, 1, 'one event — the winner\'s; the fakes captured the alt-side dispatch too');
    });
});

/*
|--------------------------------------------------------------------------
| C. The UNIQUE backstop under a REAL double-submit race
|--------------------------------------------------------------------------
*/

describe('race C — the UNIQUE(branch_id, closing_date) backstop catches what the guard cannot see', function () {
    it('lets a separate-process submit reach the INSERT against an uncommitted competitor, wait on the index entry, then take the 23505 — converted to the named refusal naming the BACKSTOP', function () {
        $service = app(CashClosingService::class);
        $branch = cncPhysicalBranch();
        $supervisor = cncSupervisor($branch);
        $alt = cncAltConnection();

        // A raw in-flight closing row on the alt connection — the unique
        // index entry is RESERVED, the account lock is NOT held (the
        // friendly guard can never see this row until it commits).
        $alt->beginTransaction();
        $alt->statement(
            'insert into cash_closings (branch_id, closing_date, opening_cash, expected_closing_cash, counted_cash, status, submitted_by, submitted_at)
             values (?, ?, 0, 0, 77, ?, ?, now())',
            [$branch->id, CNC_DAY, CashClosing::STATUS_SUBMITTED, $supervisor->id]
        );

        // The competing submit runs in a SEPARATE PHP PROCESS with its own
        // PDO sessions (a forked child would share the parent's libpq
        // sockets — its exit sends a Terminate that kills them). It passes
        // the account lock (free), passes the friendly guard (the alt row
        // is invisible until commit), reaches the INSERT and WAITS on the
        // reserved unique index entry.
        $pipes = [];
        $process = proc_open(
            sprintf(
                'APP_ENV=testing %s -d memory_limit=1G %s %d %d %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg(__DIR__.'/Fixtures/closing_backstop_child.php'),
                $branch->id,
                $supervisor->id,
                escapeshellarg(CNC_DAY)
            ),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        expect(is_resource($process))->toBeTrue('the competing submit process started');

        // ── PARENT ────────────────────────────────────────────────────────
        // Wait until the child is GENUINELY waiting on a Lock (the unique
        // index entry) — deterministic, not a sleep — then commit the
        // winner; the child's INSERT resolves as 23505.
        $deadline = microtime(true) + 15;
        $waiting = false;

        while (microtime(true) < $deadline) {
            $waiting = (int) DB::selectOne(
                "select count(*) as c from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock' and pid <> pg_backend_pid()"
            )->c > 0;

            if ($waiting) {
                break;
            }

            // The child may die before the INSERT (a bootstrap failure, a
            // refusal) — surface its output instead of polling blind.
            $status = proc_get_status($process);

            if ($status['running'] === false) {
                break;
            }

            usleep(50_000);
        }

        if (! $waiting) {
            // Diagnose honestly: stop a still-running child (so its pipes
            // close), collect its output + the live activity view, roll
            // back the alt row, and fail with the evidence — never a bare
            // "timed out".
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $activity = DB::select(
                'select pid, state, wait_event_type, wait_event, left(query, 160) as q from pg_stat_activity where datname = current_database() order by pid'
            );

            try {
                $alt->rollBack();
            } catch (Throwable) {
                // the alt session may already be gone — nothing to release
            }

            $this->fail(
                "The separate-process submit never waited on the reserved index entry.\n"
                ."CHILD STDOUT: {$stdout}\nCHILD STDERR: {$stderr}\n"
                .'LIVE ACTIVITY: '.json_encode($activity, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            );
        }

        // The waiter is genuine: commit the winner FIRST (reading the
        // pipes before the child exits would block forever — the child is
        // waiting on exactly this commit), then collect its outcome.
        $alt->commit();

        // The child's INSERT now resolves: the alt's row is committed → 23505.
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        $outcome = json_decode(trim((string) $stdout), true);

        expect($stderr)->toBe('', 'the child process wrote nothing to stderr')
            ->and($outcome)->toBeArray('the child reported a JSON outcome: '.$stdout)
            ->and($outcome['ok'])->toBeFalse()
            ->and($outcome['class'])->toBe(CashClosingException::class)
            ->and($outcome['message'])->toContain('ALREADY submitted')
            // The DB backstop is the layer that caught the concurrent
            // double-submit — the friendly guard never saw it.
            ->toContain('UNIQUE(branch_id, closing_date) backstop');

        // Exactly ONE closing row — the alt's; the child's audit rolled
        // back with its savepoint-enclosed transaction.
        $closings = CashClosing::query()->get();

        expect($closings)->toHaveCount(1)
            ->and((float) $closings->first()->counted_cash)->toBe(77.0, 'the alt row is the winner; the child wrote nothing')
            ->and(AuditLog::where('action', 'cash.closing.submit')->count())->toBe(0, 'the loser\'s audit rolled back');

        // The account lock is released and the friendly guard now sees the
        // committed winner: a further submit is refused without a race.
        try {
            $service->submit($branch, $supervisor, CNC_DAY, 0);
            $this->fail('a third submit must be refused by the same-day guard');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('same-day guard');
        }
    });
});
