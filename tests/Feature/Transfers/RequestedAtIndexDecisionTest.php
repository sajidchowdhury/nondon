<?php

/*
|--------------------------------------------------------------------------
| docs/16 R4 — the `requested_at` index decision, measured (Session 7.7)
|--------------------------------------------------------------------------
|
| The decision record (docs/16 §2-R4, landed 29 Nov 2026) promised the
| index decision would be MECHANICAL instead of memory-based: seed a
| realistic volume, EXPLAIN (ANALYZE, BUFFERS) the operational
| `requested_at` queries, evaluate the trigger conditions in writing and
| only then — if a trigger fires — add the prepared DDL
| (`CREATE INDEX CONCURRENTLY`). Session 7.7 (docs/25 §Session 7.7) is
| the owner phase that executes the procedure.
|
| THIS test is the procedure, made repeatable: it seeds 100,000
| transfer_requests rows (the trigger's volume condition, 10⁵) in one
| generate_series fixture, runs the EXACT TransferList query shapes — the
| admin's arbitrary date-range history (both pagination queries: the
| count and the page) and the branch-scoped non-admin's today pin — 21
| repetitions each, and derives p95 execution times and buffer counts.
|
| THE RECORDED DECISION (docs/16 §3-R4, updated 27 Dec 2026): at 10⁵
| rows none of the triggers fired — the p95 stayed under the 100 ms
| budget on every measured shape, there is no user report — so NO index
| was added. This test pins that decision from both sides:
|
|  - the index inventory: the four Phase 3 indexes exist and NO
|    requested_at index exists (if this assertion ever fails, the
|    decision record and the migration must change together);
|  - the measured budget: every p95 below 100 ms (if a run ever EXCEEDS
|    it, the p95 trigger has fired — re-evaluate docs/16 §3-R4 and land
|    the prepared DDL, then update this test).
*/

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\DB;

/** The R4 p95 budget (docs/16 §2-R4 — the trigger condition). */
const R4_P95_BUDGET_MS = 100;

/** The measured volume (docs/16 §3-R4 — "row count exceeds ~100,000"). */
const R4_ROWS = 100000;

/** The EXPLAIN repetitions per query shape (a stable p95 needs a sample). */
const R4_RUNS = 21;

beforeEach(function () {
    $this->seed(BranchSeeder::class);
});

/**
 * One EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) run — decoded root plan.
 *
 * @return array{ms: float, hit: int, read: int, rows: int}
 */
function r4Run(string $sql, array $bindings): array
{
    $rows = DB::select('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql, $bindings);
    $plan = json_decode(collect($rows)->pluck('QUERY PLAN')->implode(''), true)[0] ?? [];

    return [
        'ms' => (float) $plan['Execution Time'],
        'hit' => (int) ($plan['Plan']['Shared Hit Blocks'] ?? 0),
        'read' => (int) ($plan['Plan']['Shared Read Blocks'] ?? 0),
        'rows' => (int) ($plan['Plan']['Actual Rows'] ?? 0),
    ];
}

/**
 * p95 (nearest-rank) over the R4_RUNS samples.
 *
 * @param  array<int, array{ms: float, hit: int, read: int, rows: int}>  $runs
 * @return array{ms: float, hit: int, read: int, rows: int}
 */
function r4P95(array $runs): array
{
    $sorted = collect($runs)->sortBy('ms')->values();
    $rank = (int) ceil(0.95 * count($runs));

    return $sorted[$rank - 1];
}

test('R4: at 10^5 rows the operational requested_at queries stay inside the 100 ms budget and the index decision stands (no index)', function () {
    $main = Branch::where('code', 'M')->firstOrFail();
    $b1 = Branch::where('code', 'B1')->firstOrFail();
    $b2 = Branch::where('code', 'B2')->firstOrFail();
    $requester = User::factory()->create();

    // The 10⁵ fixture — one generate_series insert: requested_at spread
    // over the last year (the date-range history's realistic shape), the
    // statuses spread across the operational mix, the branches cycling
    // M/B1/B2 in both directions.
    DB::statement(
        "INSERT INTO transfer_requests (request_number, from_branch_id, to_branch_id, status, requested_by, requested_at, created_at, updated_at)
         SELECT 'TR-77-' || g,
                (ARRAY[{$main->id}, {$b1->id}, {$b2->id}])[1 + (g % 3)],
                (ARRAY[{$b1->id}, {$b2->id}, {$main->id}])[1 + (g % 3)],
                (ARRAY['pending','approved','dispatched','received','partially_received','discrepancy'])[1 + (g % 6)],
                {$requester->id},
                now() - (g || ' hours')::interval,
                now() - (g || ' hours')::interval,
                now() - (g || ' hours')::interval
         FROM generate_series(1, ".R4_ROWS.') g'
    );

    expect(DB::table('transfer_requests')->count())->toBe(R4_ROWS);

    // The EXACT operational shapes (TransferList::render(), lines 89-135):
    // the admin's arbitrary date range (a WIDE window is the worst case)
    // and the non-admin's branch-scoped today pin. paginate(25) runs the
    // count query AND the page query — both are measured.
    $wideFrom = now()->subDays(90)->toDateString();
    $wideTo = now()->toDateString();

    $queries = [
        'admin.date-range.count' => [
            'select count(*) from "transfer_requests" where "requested_at" between ? and ?',
            [$wideFrom.' 00:00:00', $wideTo.' 23:59:59'],
        ],
        'admin.date-range.page' => [
            'select * from "transfer_requests" where "requested_at" between ? and ? order by "id" desc limit 25 offset 0',
            [$wideFrom.' 00:00:00', $wideTo.' 23:59:59'],
        ],
        'branch.today.count' => [
            'select count(*) from "transfer_requests" where ("from_branch_id" = ? or "to_branch_id" = ?) and "requested_at" between ? and ?',
            [$b1->id, $b1->id, now()->subDay()->toDateString().' 00:00:00', now()->toDateString().' 23:59:59'],
        ],
        'branch.today.page' => [
            'select * from "transfer_requests" where ("from_branch_id" = ? or "to_branch_id" = ?) and "requested_at" between ? and ? order by "id" desc limit 25 offset 0',
            [$b1->id, $b1->id, now()->subDay()->toDateString().' 00:00:00', now()->toDateString().' 23:59:59'],
        ],
    ];

    $summary = [];

    foreach ($queries as $name => [$sql, $bindings]) {
        $runs = [];
        for ($i = 0; $i < R4_RUNS; $i++) {
            $runs[] = r4Run($sql, $bindings);
        }

        $p95 = r4P95($runs);
        $summary[$name] = $p95;

        // THE BUDGET (the p95 trigger — docs/16 §2-R4). A failure here is
        // the trigger firing: re-evaluate the decision record, land the
        // prepared DDL (CREATE INDEX CONCURRENTLY, single-column or the
        // composite (from_branch_id, requested_at) per the plan shape),
        // then update this test and docs/16 §3-R4 together.
        expect($p95['ms'])->toBeLessThan(
            R4_P95_BUDGET_MS,
            "R4 p95 trigger FIRED for {$name}: ".round($p95['ms'], 2).' ms >= '.R4_P95_BUDGET_MS
            .' ms — re-evaluate docs/16 §3-R4 and land the prepared DDL before touching this test'
        );
    }

    // THE INDEX INVENTORY (the decision's enforceable half): the four
    // Phase 3 indexes exist; NOTHING indexes requested_at.
    $indexes = collect(DB::select(
        "SELECT indexdef FROM pg_indexes WHERE tablename = 'transfer_requests'"
    ))->pluck('indexdef')->map(fn ($def) => strtolower($def));

    expect($indexes->contains(fn ($def) => str_contains($def, '(status)')))->toBeTrue()
        ->and($indexes->contains(fn ($def) => str_contains($def, 'from_branch_id, to_branch_id')))->toBeTrue()
        ->and($indexes->contains(fn ($def) => str_contains($def, 'from_branch_id, status')))->toBeTrue()
        ->and($indexes->contains(fn ($def) => str_contains($def, 'to_branch_id, status')))->toBeTrue()
        ->and($indexes->contains(fn ($def) => str_contains($def, 'requested_at')))->toBeFalse(
            'a requested_at index exists but docs/16 §3-R4 records NO index — update the decision record and this test together'
        );

    // THE RECORDED NUMBERS (docs/25 §Session 7.7 execution notes + the
    // commit message) — printed for the record.
    foreach ($summary as $name => $p95) {
        dump("7.7 R4 [{$name}] p95: ".round($p95['ms'], 2).' ms — buffers hit/read: '
            .$p95['hit'].'/'.$p95['read'].' — plan rows: '.$p95['rows']);
    }
});
