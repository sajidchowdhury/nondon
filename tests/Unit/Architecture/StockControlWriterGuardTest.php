<?php

/*
|--------------------------------------------------------------------------
| StockControlWriterGuardTest — the Phase 7 movement types have exactly the
| sanctioned writers
|--------------------------------------------------------------------------
|
| Session 7.4 (docs/25 §Session 7.4 deliverable 5 — the CashWriterGuardTest
| pattern applied to the movement ledger): the five garment movement types
| Phase 7 governs are written by exactly these files, through
| InventoryMovementService::record() and nothing else:
|
|   - stock_count_freeze / stock_count_release  → StockCountService (7.2 / 7.4)
|   - missing_report                             → StockCountService::submit (7.4)
|                                                   + TransferService (Phase 3 — WF-7
|                                                   shortage, the original writer)
|   - stock_adjustment / recovery                → StockAdjustmentService (7.4;
|                                                   7.5/7.6 join for the out-of-
|                                                   count reports)
|   - InventoryMovementService / InventoryMovement: the registry + the
|     constants themselves (the definitions are not writes).
|
| The GarmentWriterGuardTest (ADR-020) already guarantees every garment
| write goes through record(); THIS guard pins WHO may name the Phase 7
| types at all — a new writer must join the allow-list, which forces the
| decision into review. Migrations are excluded (schema DDL); docblocks
| and comments are skipped (a mention in prose is not a write).
*/

use Illuminate\Support\Str;

function stockControlWriterAllowList(): array
{
    return [
        // The registry + the vocabulary definitions.
        'app/Modules/Inventory/Services/InventoryMovementService.php',
        'app/Modules/Inventory/Models/InventoryMovement.php',

        // The freeze, the release and the count's missing reports.
        'app/Modules/StockCount/Services/StockCountService.php',

        // The admin's adjustments (stock_adjustment + recovery).
        'app/Modules/StockCount/Services/StockAdjustmentService.php',

        // The Phase 3 WF-7 shortage writer of missing_report (the
        // transfer path — kept intact, pinned since Phase 3).
        'app/Modules/Transfers/Services/TransferService.php',

        // The recovery flow (7.5): READS the garment's missing_report
        // movement to link the pending restore adjustment to it
        // (missing_movement_id — decision 6); every garment WRITE goes
        // through the shared decidePending() in StockAdjustmentService.
        'app/Modules/StockCount/Services/GarmentRecoveryService.php',

        // The misplaced flow (7.6): WRITES the missing_report movement
        // (WF-21 step 3b — the garment is missing from its recorded branch
        // the moment the report lands) and links the pending
        // location_change adjustment to it (missing_movement_id); the
        // approval's stock_adjustment movement rides the shared
        // decidePending() like every other decision.
        'app/Modules/StockCount/Services/MisplacedGarmentService.php',

        // The Phase 3 history screen's display-LABEL map — a read-only
        // translation of every movement type to prose (zero writes: pinned
        // by the third test's no-raw-insert sweep on the real writers).
        'app/Modules/Inventory/Services/MovementHistoryService.php',
    ];
}

/** The five governed types — as constants and as raw literals. */
function stockControlTypePatterns(): string
{
    return '/\b(?:TYPE_STOCK_COUNT_FREEZE|TYPE_STOCK_COUNT_RELEASE|TYPE_STOCK_ADJUSTMENT|TYPE_RECOVERY|TYPE_MISSING_REPORT)\b'
        .'|[\'"](stock_count_freeze|stock_count_release|stock_adjustment|recovery|missing_report)[\'"]/';
}

/**
 * Lines naming a governed type outside comments/docblocks. Docblock lines
 * (`* ...`) and `//` comments are prose, not writes.
 */
function stockControlWriteViolations(string $content): array
{
    $violations = [];

    foreach (preg_split('/\r\n|\r|\n/', $content) as $index => $line) {
        $trimmed = ltrim($line);

        if ($trimmed === '' || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*')) {
            continue;
        }

        if (preg_match(stockControlTypePatterns(), $line) === 1) {
            $violations[$index + 1] = $line;
        }
    }

    return $violations;
}

function stockControlScanFiles(): array
{
    $files = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = Str::after($file->getPathname(), base_path().DIRECTORY_SEPARATOR);

        if (str_contains($relative, 'Database'.DIRECTORY_SEPARATOR.'Migrations')) {
            continue;
        }

        $files[$relative] = $file->getPathname();
    }

    ksort($files);

    return $files;
}

test('guard scanner detects governed-type mentions outside comments (self-test — a guard that cannot fail is dead)', function () {
    $violating = <<<'PHP'
        <?php
        $this->movements->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, []);
        $this->movements->record($garment, 'recovery', []);
        $type = InventoryMovement::TYPE_MISSING_REPORT;
        // InventoryMovement::TYPE_STOCK_COUNT_FREEZE in prose — not a write
        * InventoryMovement::TYPE_STOCK_COUNT_RELEASE in a docblock — not a write
        PHP;

    $violations = stockControlWriteViolations($violating);

    expect(array_keys($violations))->toBe([2, 3, 4]);

    // A clean file produces zero violations.
    expect(stockControlWriteViolations(<<<'PHP'
        <?php
        $this->movements->record($garment, InventoryMovement::TYPE_SALE, []);
        $x = Garment::STATUS_FROZEN;
        $note = 'the recovery flow is 7.5';
        PHP))->toBeEmpty();
});

test('the Phase 7 movement types are named only by the sanctioned writers', function () {
    $allowList = stockControlWriterAllowList();

    foreach ($allowList as $relative) {
        expect(file_exists(base_path($relative)))->toBeTrue("Guard allow-list entry missing on disk: {$relative}");
    }

    $offenders = [];

    foreach (stockControlScanFiles() as $relative => $absolute) {
        if (in_array($relative, $allowList, true)) {
            continue;
        }

        $violations = stockControlWriteViolations((string) file_get_contents($absolute));

        foreach ($violations as $lineNumber => $line) {
            $offenders[] = "{$relative}:{$lineNumber} {$line}";
        }
    }

    expect($offenders)->toBe([], "A Phase 7 movement type is named outside the sanctioned writers:\n".implode("\n", $offenders));
});

test('the sanctioned WRITERS really go through InventoryMovementService::record() — no raw ledger inserts anywhere', function () {
    foreach (['app/Modules/StockCount/Services/StockCountService.php', 'app/Modules/StockCount/Services/StockAdjustmentService.php'] as $relative) {
        $source = (string) file_get_contents(base_path($relative));

        expect($source)->toContain('InventoryMovementService')
            ->and($source)->toContain('->record(')
            ->not->toContain('InventoryMovement::create')
            ->not->toContain("DB::table('inventory_movements')")
            ->not->toContain('insert into inventory_movements');
    }
});

test('the label map is a pure reader — no record() call, no model create, no insert of any kind', function () {
    $source = (string) file_get_contents(base_path('app/Modules/Inventory/Services/MovementHistoryService.php'));

    expect($source)->not->toContain('->record(')
        ->not->toContain('::create')
        ->not->toContain('->insert(')
        ->not->toContain('->update(')
        ->not->toContain('->delete(');
});
