<?php

/*
|--------------------------------------------------------------------------
| Session 7.1 — StockCountNumberService: CNT-{YY}-{NNNNN}
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.1 acceptance criterion 2 (the 6.5/6.6 pattern — the
| ReturnNumberService twin):
|
|  - numbers are SEQUENTIAL WITHIN the fiscal year (CNT-{prefix}-00001…);
|  - the counter RESTARTS per fiscal year (the per-FY document_sequences
|    row — two FYs never share a sequence);
|  - a CLOSED fiscal year refuses BY NAME — and the refusal consumes NO
|    counter (a closed FY's document_sequences row must not exist and the
|    active FY's must be untouched);
|  - the advisory offset is EXACTLY 9000009 (the next free offset after
|    the eight services before it) and NO OTHER number service claims it —
|    the registry drift guard;
|  - the number format is CNT-{serial_prefix}-{NNNNN}, five-wide,
|    zero-padded.
|
| Every generation runs inside DB::transaction — the lock is
| pg_advisory_xact_lock (transaction-scoped; the 5.1 contention pattern).
| The first business caller is StockCountService (Session 7.2).
*/

use App\Modules\Courier\Services\CourierSettlementNumberService;
use App\Modules\DamagedStock\Services\DamageReportNumberService;
use App\Modules\Expenses\Services\ExpenseNumberService;
use App\Modules\Online\Services\OnlineOrderNumberService;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\Purchasing\Services\SupplierPaymentNumberService;
use App\Modules\Returns\Services\ReturnNumberService;
use App\Modules\Sales\Services\SaleNumberService;
use App\Modules\StockCount\Services\StockCountNumberService;
use App\Modules\Transfers\Services\TransferNumberService;
use Database\Seeders\FiscalYearSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(FiscalYearSeeder::class);
});

describe('CNT numbering (docs/25 §Session 7.1 deliverable 2)', function () {
    it('generates SEQUENTIAL numbers within one fiscal year — CNT-{YY}-{00001, 00002, …}', function () {
        $fy = FiscalYear::active()->first();
        $service = new StockCountNumberService;

        $numbers = DB::transaction(function () use ($service, $fy) {
            return [
                $service->generateNextCountNumber($fy),
                $service->generateNextCountNumber($fy),
                $service->generateNextCountNumber($fy),
            ];
        });

        expect($numbers[0])->toBe('CNT-'.$fy->serial_prefix.'-00001')
            ->and($numbers[1])->toBe('CNT-'.$fy->serial_prefix.'-00002')
            ->and($numbers[2])->toBe('CNT-'.$fy->serial_prefix.'-00003');
    });

    it('RESTARTS the counter per fiscal year — two FYs never share a sequence', function () {
        $fyA = FiscalYear::active()->first();
        $fyB = FiscalYear::factory()->create(['serial_prefix' => '99', 'is_active' => false, 'is_closed' => false]);
        $service = new StockCountNumberService;

        [$a1, $a2, $b1] = DB::transaction(function () use ($service, $fyA, $fyB) {
            return [
                $service->generateNextCountNumber($fyA),
                $service->generateNextCountNumber($fyA),
                $service->generateNextCountNumber($fyB),
            ];
        });

        expect($a1)->toBe('CNT-'.$fyA->serial_prefix.'-00001')
            ->and($a2)->toBe('CNT-'.$fyA->serial_prefix.'-00002')
            ->and($b1)->toBe('CNT-'.$fyB->serial_prefix.'-00001', 'the second FY restarts at 00001');
    });

    it('refuses a CLOSED fiscal year BY NAME — and consumes NO counter', function () {
        $fy = FiscalYear::active()->first();
        $closed = FiscalYear::factory()->create(['serial_prefix' => '88', 'is_active' => false, 'is_closed' => true]);
        $service = new StockCountNumberService;

        try {
            DB::transaction(fn () => $service->generateNextCountNumber($closed));
            $this->fail('a closed FY must refuse count numbers');
        } catch (ValidationException $e) {
            // The refusal NAMES the fiscal year (decision 9) and the rule.
            expect($e->errors()['fiscal_year'][0])
                ->toContain($closed->name)
                ->toContain('closed');
        }
        // The refusal consumed NOTHING: the closed FY has no counter row and
        // the active FY's row is untouched.
        expect(DB::table('document_sequences')
            ->where('fiscal_year_id', $closed->id)->where('doc_type', 'stock_count')->exists())->toBeFalse();

        // And the active FY still issues 00001 next (nothing was burned).
        $next = DB::transaction(fn () => $service->generateNextCountNumber($fy));
        expect($next)->toBe('CNT-'.$fy->serial_prefix.'-00001');
    });

    it('claims advisory offset EXACTLY 9000009 — the next free offset after the eight services before it', function () {
        expect(StockCountNumberService::LOCK_OFFSET)->toBe(9000009)
            ->and(StockCountNumberService::DOC_TYPE)->toBe('stock_count')
            ->and(StockCountNumberService::PREFIX)->toBe('CNT');
    });

    it('shares the offset registry with NO other number service — the drift guard', function () {
        // Every other lock-key user in app/, with their claimed offsets.
        // FiscalYearService claims 9000000 as a LITERAL (the Phase 1 shape —
        // "$lockKey = 9000000 + $fiscalYear->id"); its literal is pinned by
        // source inspection below.
        $registry = [
            SaleNumberService::class => 9000001,
            TransferNumberService::class => 9000002,
            OnlineOrderNumberService::class => 9000003,
            CourierSettlementNumberService::class => 9000004,
            ReturnNumberService::class => 9000005,
            DamageReportNumberService::class => 9000006,
            ExpenseNumberService::class => 9000007,
            SupplierPaymentNumberService::class => 9000008,
        ];

        foreach ($registry as $class => $offset) {
            $const = (new ReflectionClass($class))->getConstant('LOCK_OFFSET');
            expect($const)->toBe($offset, "{$class} must keep offset {$offset}")
                ->and($const)->not->toBe(StockCountNumberService::LOCK_OFFSET, "{$class} must not collide with CNT 9000009");
        }

        // The Phase 1 garment-serial allocation's literal (9000000).
        $fyService = (new ReflectionClass(FiscalYearService::class))
            ->getFileName();
        expect(str_contains((string) file_get_contents($fyService), '$lockKey = 9000000 +'))
            ->toBeTrue('FiscalYearService keeps the 9000000 garment-serial offset')
            ->and(str_contains((string) file_get_contents($fyService), '9000009'))
            ->toBeFalse('the FY service must not drift onto the CNT offset');
    });

    it('uses the per-FY document_sequences row keyed by doc_type stock_count', function () {
        $fy = FiscalYear::active()->first();
        $service = new StockCountNumberService;

        DB::transaction(fn () => $service->generateNextCountNumber($fy));

        $row = DB::table('document_sequences')
            ->where('fiscal_year_id', $fy->id)
            ->where('doc_type', 'stock_count')
            ->first();

        expect($row)->not->toBeNull()
            ->and((int) $row->current_seq)->toBe(1);
    });
});
