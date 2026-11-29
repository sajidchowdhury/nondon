<?php

use App\Modules\Inventory\Models\Garment;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| GarmentWriterGuardTest — mechanical enforcement of ADR-020 (Session R1)
|--------------------------------------------------------------------------
|
| ADR-020 (docs/10): garment state (current_status / branch / location /
| reservation reference) is mutated EXCLUSIVELY through
| InventoryMovementService::record(), running inside the CALLER's
| transaction, after the caller has acquired SELECT ... FOR UPDATE row
| locks (ascending garments.id order for multi-garment sets).
|
| SaleService and TransferService follow this convention (Session 3.12.1).
| This test makes the convention MECHANICALLY enforced instead of
| review-discipline-enforced:
|
|   1. The Garment model exposes no status-mutating methods (the legacy
|      reserve()/releaseReservation()/markSold()/markDamaged()/markMissing()/
|      markInTransit()/relocate() bypass paths were deleted in R1 — they
|      skipped the movement ledger, the audit trail, and every lock).
|   2. The Garment model source performs no writes (no update/save/fill/
|      projection writes) — it is a read + query-scope + accessor model.
|   3. No source file outside the sanctioned allow-list performs a
|      garment-state write (Eloquent writes on Garment, direct status
|      assignments, projection writes, creation, raw SQL on `garments`).
|   4. The scanner itself is proven to DETECT violations (self-test) —
|      a guard that cannot fail is a dead test (the T4 lesson, docs/15 §B.3).
|
| Deliberate friction: a new garment-state writer requires updating the
| allow-list below, which forces the decision into code review.
|
| Line-level exemptions use `// guard-allow: <reason>` and are only
| honoured on lines the scanner would otherwise flag — an annotation
| on a clean line fails the suite, so exemptions can never rot.
|
*/

/**
 * The only files in app/ permitted to write garment state or its
 * projection. Kept minimal on purpose.
 */
function garmentWriterAllowList(): array
{
    return [
        // The single sanctioned state-mutation path (ADR-020 §1).
        'app/Modules/Inventory/Services/InventoryMovementService.php',

        // Creation of NEW garments (initial `available` state) — the only
        // unlocked write, since the rows do not exist yet (ADR-020 §1).
        'app/Modules/Inventory/Services/GarmentIdentityService.php',

        // Projection-only rebuild/repair utility — writes the projection
        // mirror, never the garment. Drift is detected by the R3
        // projection/ledger/browser consistency test (docs/16 §Session R3).
        'app/Modules/Inventory/Services/StockProjectionService.php',

        // The model itself: guarded separately (no mutators, no writes).
        'app/Modules/Inventory/Models/Garment.php',
    ];
}

/**
 * Patterns that indicate a garment-state write. Line-based so every
 * violation has one exact, reportable source line.
 */
function garmentWritePatterns(): array
{
    return [
        'eloquent-update-on-garment-model' => '/Garment\s*::.*->update\s*\(/i',
        'garment-variable-update' => '/garment\w*->update\s*\(/i',
        'garment-variable-save' => '/garment\w*->save\s*\(/i',
        'garment-variable-fill' => '/garment\w*->fill\s*\(/i',
        'direct-status-assignment' => '/->current_status\s*=(?![=>])/',
        'projection-write' => '/GarmentCurrentStock\s*::\s*(updateOrCreate|create|insert)\b/i',
        'garment-creation' => '/Garment\s*::\s*(create|factory)\b/i',
        'garment-instantiation' => '/\bnew\s+Garment\b/',
        'raw-sql-on-garments' => '/DB::(statement|unprepared|update|insert|delete)\s*\(\s*["\'][^"\']*\bgarments\b/i',
    ];
}

/**
 * Scan one file's content and return [lineNumber => entries] for every
 * line matching a write pattern.
 */
function garmentWriteViolations(string $content): array
{
    $violations = [];

    foreach (preg_split('/\r\n|\r|\n/', $content) as $index => $line) {
        foreach (garmentWritePatterns() as $name => $pattern) {
            if (preg_match($pattern, $line) === 1) {
                $violations[$index + 1][] = ['pattern' => $name, 'line' => $line];

                break;
            }
        }
    }

    return $violations;
}

/**
 * Line numbers carrying a guard-allow exemption annotation.
 */
function guardAllowLines(string $content): array
{
    $exempt = [];

    foreach (preg_split('/\r\n|\r|\n/', $content) as $index => $line) {
        if (str_contains($line, 'guard-allow:')) {
            $exempt[$index + 1] = $line;
        }
    }

    return $exempt;
}

/**
 * All app/ PHP source files the generic writer scan covers.
 * Migrations are excluded: schema DDL on garments (ALTER TABLE ...) is a
 * legitimate migration concern; data mutation via migrations is not part
 * of the runtime write path this guard enforces.
 */
function garmentWriterScanFiles(): array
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

test('guard scanner detects garment-state writes (self-test — a guard that cannot fail is dead)', function () {
    $violating = <<<'PHP'
        <?php
        $garment = Garment::find(1);
        $garment->update(['current_status' => 'sold']);
        $alsoBad = Garment::query()->where('id', 2)->update(['current_status' => 'sold']);
        $direct = $garment->current_status = 'sold';
        $projection = GarmentCurrentStock::updateOrCreate(['garment_id' => 1], []);
        $created = Garment::create(['current_status' => 'available']);
        $new = new Garment;
        DB::statement("UPDATE garments SET current_status = 'sold' WHERE id = 3");
        PHP;

    $violations = garmentWriteViolations($violating);

    expect($violations)->not->toBeEmpty();

    $patternsHit = collect($violations)->flatten(1)->pluck('pattern')->unique()->values()->all();

    expect($patternsHit)->toContain('garment-variable-update')
        ->toContain('eloquent-update-on-garment-model')
        ->toContain('direct-status-assignment')
        ->toContain('projection-write')
        ->toContain('garment-creation')
        ->toContain('garment-instantiation')
        ->toContain('raw-sql-on-garments');

    // A clean file produces zero violations.
    expect(garmentWriteViolations(<<<'PHP'
        <?php
        $status = $garment->current_status;
        $this->update(['other_model_field' => 1]);
        GarmentCurrentStock::where('garment_id', 1)->get();
        if ($garment->current_status === 'sold') { /* read */ }
        PHP))->toBeEmpty();
});

test('garment model exposes no status-mutating methods (ADR-020 §4)', function () {
    $banned = [
        'reserve',
        'releaseReservation',
        'markSold',
        'markDamaged',
        'markMissing',
        'markInTransit',
        'relocate',
        'updateCurrentStock',
    ];

    $reflection = new ReflectionClass(Garment::class);

    foreach ($banned as $method) {
        expect($reflection->hasMethod($method))->toBeFalse(
            "Garment::{$method}() must not exist — garment state is mutated only via InventoryMovementService::record() under the ADR-020 caller-lock rule. If you genuinely need a new state writer, extend InventoryMovementService and update the guard allow-list."
        );
    }
});

test('garment model performs no writes — read and query-scope model only (ADR-020 §4)', function () {
    $source = file_get_contents(app_path('Modules/Inventory/Models/Garment.php'));

    expect($source)->not->toBeFalse();

    foreach (['->update(', '->save(', '->fill(', 'updateOrCreate', 'GarmentCurrentStock::create'] as $forbidden) {
        expect($source)->not->toContain($forbidden);
    }
});

test('no code outside the sanctioned allow-list writes garment state (ADR-020 §1)', function () {
    $allowList = garmentWriterAllowList();

    foreach ($allowList as $relative) {
        expect(file_exists(base_path($relative)))->toBeTrue("Guard allow-list entry missing on disk: {$relative}");
    }

    $offenders = [];

    foreach (garmentWriterScanFiles() as $relative => $absolute) {
        if (in_array($relative, $allowList, true)) {
            continue;
        }

        $content = file_get_contents($absolute);
        $violations = garmentWriteViolations($content);
        $exemptLines = guardAllowLines($content);

        foreach ($violations as $lineNumber => $entries) {
            if (isset($exemptLines[$lineNumber])) {
                // Annotated exemption: honoured only because this line
                // genuinely matches a pattern (that is why it is in
                // $violations at all).
                continue;
            }

            foreach ($entries as $entry) {
                $offenders[] = sprintf(
                    '%s:%d [%s] %s',
                    $relative,
                    $lineNumber,
                    $entry['pattern'],
                    trim($entry['line'])
                );
            }
        }

        foreach ($exemptLines as $lineNumber => $line) {
            if (! isset($violations[$lineNumber])) {
                $offenders[] = sprintf(
                    '%s:%d [vacuous guard-allow annotation — must sit on a line the scanner flags] %s',
                    $relative,
                    $lineNumber,
                    trim($line)
                );
            }
        }
    }

    expect($offenders)->toBeEmpty(sprintf(
        "ADR-020 violation: garment state must be written ONLY via InventoryMovementService::record() (caller holds the row locks — see docs/10 ADR-020 and docs/16 §Session R1). Offending lines:\n%s",
        implode("\n", $offenders)
    ));
});
