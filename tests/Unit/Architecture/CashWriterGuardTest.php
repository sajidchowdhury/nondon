<?php

/*
|--------------------------------------------------------------------------
| CashWriterGuardTest — mechanical enforcement of the ONE ledger writer
|--------------------------------------------------------------------------
|
| Session 6.1 (docs/23 §Session 6.1 acceptance criterion 2 — the
| GarmentWriterGuardTest pattern applied to money, docs/23 §3.7 decision 3,
| docs/24 §4.5 crux E): from 6.1 onward the ONLY code that mutates
| cash_accounts.current_balance or inserts cash_transactions rows is
| CashLedgerService — plus the TWO proven Phase 4/5 writers, which keep
| their implementations untouched (consolidating them is explicitly NOT
| this phase's job; their guard tests pin their behavior):
|
|   - CourierSettlementService (Phase 4): 'courier_settlement' credits.
|   - ReturnService / OnlineReturnService (Phase 5): 'refund_disbursement'
|     debits + the Path B 'advance_receipt' credit (ADR-025/026).
|
| This test makes the convention MECHANICALLY enforced instead of
| review-discipline-enforced:
|
|   1. The cash models expose no mutating methods and perform no writes —
|      read + relation models only.
|   2. No source file outside the sanctioned allow-list performs a cash
|      write (Eloquent writes on the models, variable-based mirror
|      updates, current_balance assignments, raw SQL / query-builder
|      writes on the two tables, account creation).
|   3. The scanner itself is proven to DETECT violations (self-test) —
|      a guard that cannot fail is a dead test (the T4 lesson).
|   4. The MODEL MOVE is pinned: no app source references the old
|      App\Modules\Courier\Models\Cash* namespace (the docblock's own
|      instruction, executed with zero behavioral change).
|
| Deliberate friction: a new cash writer requires updating the allow-list
| below, which forces the decision into code review (and its session's
| docs). Migrations are excluded from the scan — schema DDL on the cash
| tables is a legitimate migration concern (the GarmentWriterGuard
| convention); the seeder (database/) is outside app/ and legitimate.
|
| Line-level exemptions use `// guard-allow: <reason>` and are only
| honoured on lines the scanner would otherwise flag — an annotation on a
| clean line fails the suite, so exemptions can never rot.
*/

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use Illuminate\Support\Str;

/**
 * The only files in app/ permitted to write cash state (balance mirror or
 * ledger rows) or create accounts. Kept minimal on purpose.
 */
function cashWriterAllowList(): array
{
    return [
        // The ONE sanctioned Phase 6 ledger writer (docs/23 §3.7 decision 3)
        // — posts, pairs, and the lazy salesperson-account provisioning.
        'app/Modules/Cash/Services/CashLedgerService.php',

        // The proven Phase 4 writer — kept intact by documented design
        // (consolidation is NOT Phase 6's job; its guard test pins it).
        'app/Modules/Courier/Services/CourierSettlementService.php',

        // The proven Phase 5 writers (ADR-025/026) — kept intact.
        'app/Modules/Returns/Services/ReturnService.php',
        'app/Modules/Returns/Services/OnlineReturnService.php',

        // The models themselves: guarded separately (no mutators, no writes).
        'app/Modules/Cash/Models/CashAccount.php',
        'app/Modules/Cash/Models/CashTransaction.php',
    ];
}

/**
 * Patterns that indicate a cash write. Line-based so every violation has
 * one exact, reportable source line.
 */
function cashWritePatterns(): array
{
    return [
        'ledger-row-creation' => '/CashTransaction\s*::\s*(create|insert|updateOrCreate|factory)\b/i',
        'ledger-variable-write' => '/cashTransaction\w*->(update|save|fill|delete)\s*\(/i',
        'ledger-query-write' => '/CashTransaction\s*::\s*query\(\)->(update|insert|delete|increment|decrement)\b/i',
        'account-creation' => '/CashAccount\s*::\s*(create|insert|updateOrCreate|factory|firstOrCreate)\b/i',
        'account-variable-write' => '/\baccount\w*->(update|save|fill|delete)\s*\(/i',
        'balance-assignment' => '/->current_balance\s*=(?![=>])/i',
        'raw-sql-cash' => '/DB::(statement|unprepared|update|insert|delete|select)\s*\(\s*["\'][^"\']*\b(cash_transactions|cash_accounts)\b/i',
        'query-builder-cash' => '/DB::table\(\s*["\'](cash_transactions|cash_accounts)["\']\s*\)\s*->\s*(insert|update|delete|increment|decrement|updateOrInsert)\b/i',
    ];
}

/**
 * Scan one file's content and return [lineNumber => entries] for every
 * line matching a write pattern.
 */
function cashWriteViolations(string $content): array
{
    $violations = [];

    foreach (preg_split('/\r\n|\r|\n/', $content) as $index => $line) {
        foreach (cashWritePatterns() as $name => $pattern) {
            if (preg_match($pattern, $line) === 1) {
                $violations[$index + 1][] = ['pattern' => $name, 'line' => $line];

                break;
            }
        }
    }

    return $violations;
}

/**
 * Line numbers carrying a guard-allow exemption annotation that COULD be
 * a cash exemption. Only annotations on cash-adjacent lines are checked
 * for vacuousness — the GarmentWriterGuard owns its own annotations
 * (e.g. ReceivingService's garment-bookkeeping exemption), and a cash
 * guard must never police another guard's markers.
 */
function cashGuardAllowLines(string $content): array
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
 * All app/ PHP source files the generic writer scan covers. Migrations
 * are excluded: schema DDL on the cash tables is a legitimate migration
 * concern (the GarmentWriterGuard convention).
 */
function cashWriterScanFiles(): array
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

test('guard scanner detects cash writes (self-test — a guard that cannot fail is dead)', function () {
    $violating = <<<'PHP'
        <?php
        $row = CashTransaction::create(['amount' => 1]);
        $cashTransactionRow->update(['amount' => 2]);
        CashTransaction::query()->update(['amount' => 3]);
        $account = CashAccount::firstOrCreate(['account_type' => 'salesperson']);
        $account->update(['current_balance' => 5]);
        $accountBalance = $account->current_balance = 9;
        DB::statement("UPDATE cash_accounts SET current_balance = 0");
        DB::table('cash_transactions')->insert(['amount' => 1]);
        PHP;

    $violations = cashWriteViolations($violating);

    expect($violations)->not->toBeEmpty();

    $patternsHit = collect($violations)->flatten(1)->pluck('pattern')->unique()->values()->all();

    expect($patternsHit)->toContain('ledger-row-creation')
        ->toContain('ledger-variable-write')
        ->toContain('ledger-query-write')
        ->toContain('account-creation')
        ->toContain('account-variable-write')
        ->toContain('balance-assignment')
        ->toContain('raw-sql-cash')
        ->toContain('query-builder-cash');

    // A clean file produces zero violations (reads and unrelated writes
    // must never trip the scanner).
    expect(cashWriteViolations(<<<'PHP'
        <?php
        $balance = $account->current_balance;
        CashTransaction::query()->where('amount', '>', 0)->count();
        CashAccount::where('account_type', 'branch')->get();
        $order->update(['status' => 'paid']);
        $this->update(['performed_at' => now()]);
        PHP))->toBeEmpty();
});

test('cash models expose no mutating methods and perform no writes (ADR-025 §6.1 completion)', function () {
    foreach ([CashAccount::class, CashTransaction::class] as $model) {
        $reflection = new ReflectionClass($model);
        $source = file_get_contents((string) $reflection->getFileName());

        foreach (['->update(', '->save(', '->fill(', '->delete(', 'updateOrCreate', '::create', '::insert'] as $forbidden) {
            expect($source)->not->toContain($forbidden, "{$model} must be a read + relation model");
        }
    }
});

test('no code outside the sanctioned allow-list writes cash state (docs/23 §3.7 decision 3)', function () {
    $allowList = cashWriterAllowList();

    foreach ($allowList as $relative) {
        expect(file_exists(base_path($relative)))->toBeTrue("Guard allow-list entry missing on disk: {$relative}");
    }

    $offenders = [];

    foreach (cashWriterScanFiles() as $relative => $absolute) {
        if (in_array($relative, $allowList, true)) {
            continue;
        }

        $content = file_get_contents($absolute);
        $violations = cashWriteViolations($content);
        $exemptLines = cashGuardAllowLines($content);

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
            // A vacuous annotation is one that sits on a CASH-ADJACENT
            // line the scanner does not flag — annotations owned by other
            // guards (garment bookkeeping, etc.) are not this guard's
            // business.
            $cashAdjacent = preg_match('/\b(cash_transactions|cash_accounts|CashTransaction|CashAccount|current_balance)\b/i', $line) === 1;

            if (! isset($violations[$lineNumber]) && $cashAdjacent) {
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
        "Cash-ledger violation: current_balance / cash_transactions must be written ONLY via CashLedgerService (the ONE Phase 6 writer) or the two proven Phase 4/5 writers — see docs/23 §3.7 decision 3, docs/24 §4.5 crux E. Offending lines:\n%s",
        implode("\n", $offenders)
    ));
});

test('the model move is complete — no source references the old Courier cash namespace (the docblock instruction)', function () {
    foreach (cashWriterScanFiles() as $relative => $absolute) {
        $content = file_get_contents($absolute);

        expect($content)->not->toContain('App\\Modules\\Courier\\Models\\Cash', "{$relative} still references the pre-6.1 model location — update it to App\\Modules\\Cash\\Models\\*");
    }
});

test('CashLedgerService declares EXACTLY the seven Phase 6 types (the vocabulary the flows pin)', function () {
    $source = file_get_contents(app_path('Modules/Cash/Services/CashLedgerService.php'));

    // The declared set must be built from the model's type constants — a
    // hand-typed string set could drift from the CHECK vocabulary.
    foreach ([
        'TYPE_SALE_COLLECTION',
        'TYPE_HANDOVER_OUT',
        'TYPE_HANDOVER_IN',
        'TYPE_EXPENSE',
        'TYPE_ADJUSTMENT',
        'TYPE_OPENING_BALANCE',
        'TYPE_SUPPLIER_PAYMENT',
    ] as $constant) {
        expect($source)->toContain("CashTransaction::{$constant}");
    }

    // And must NOT declare the two re-deferred / foreign-writer types.
    expect($source)->not->toContain('CashTransaction::TYPE_BANK_DEPOSIT')
        ->and($source)->not->toContain('CashTransaction::TYPE_COURIER_SETTLEMENT')
        ->and($source)->not->toContain('CashTransaction::TYPE_REFUND_DISBURSEMENT')
        ->and($source)->not->toContain('CashTransaction::TYPE_ADVANCE_RECEIPT');
});

/*
|--------------------------------------------------------------------------
| Session 6.4 — THE ADJUSTMENT RED LINE (docs/23 §3.7 decision 7, WF-15
| step 5, ADR-029): the `adjustment` ledger type has exactly ONE writer.
|--------------------------------------------------------------------------
*/

/**
 * The only files in app/ permitted even to NAME the `adjustment` type:
 * the model's constant, the ONE ledger writer's declared set, and the ONE
 * writer — CashDiscrepancyService (resolveClosing / resolveMismatch). Any
 * other service, listener, component or job that references the type is a
 * new deduction path by construction and fails the suite.
 */
function adjustmentTypeAllowList(): array
{
    return [
        'app/Modules/Cash/Models/CashTransaction.php',
        'app/Modules/Cash/Services/CashLedgerService.php',
        'app/Modules/Cash/Services/CashDiscrepancyService.php',
    ];
}

test('the adjustment ledger type has exactly ONE writer — CashDiscrepancyService, through CashLedgerService (no automatic deduction path)', function () {
    $allowList = adjustmentTypeAllowList();

    foreach ($allowList as $relative) {
        expect(file_exists(base_path($relative)))->toBeTrue("Adjustment allow-list entry missing on disk: {$relative}");
    }

    $offenders = [];

    foreach (cashWriterScanFiles() as $relative => $absolute) {
        if (in_array($relative, $allowList, true)) {
            continue;
        }

        if (preg_match('/TYPE_ADJUSTMENT\b|[\'"]adjustment[\'"]/', file_get_contents($absolute)) === 1) {
            $offenders[] = $relative;
        }
    }

    expect($offenders)->toBeEmpty(sprintf(
        "Adjustment red line: the `adjustment` ledger type may be written ONLY by CashDiscrepancyService (the explicit, reasoned admin action inside a resolution) — see docs/23 §3.7 decision 7, ADR-029. Offending files:\n%s",
        implode("\n", $offenders)
    ));

    // The ONE writer really writes it — through the ONE ledger writer,
    // inside its two resolution methods (the only `post(` call sites that
    // carry the type are in CashDiscrepancyService).
    $source = file_get_contents(app_path('Modules/Cash/Services/CashDiscrepancyService.php'));

    expect($source)->toContain('CashTransaction::TYPE_ADJUSTMENT')
        ->toContain('$this->ledger->post(')
        ->toContain('public function resolveClosing(')
        ->toContain('public function resolveMismatch(');
});

test('no salary deduction or financial effect exists anywhere — WF-15 step 5 is a policy red line (ADR-009)', function () {
    // The ONE writer is exempt from the word scan: its docblock is where
    // the policy itself is DOCUMENTED (and the assertions below pin that
    // documentation). Everywhere else, even the WORD is a smell.
    $policySite = 'app/Modules/Cash/Services/CashDiscrepancyService.php';

    foreach (cashWriterScanFiles() as $relative => $absolute) {
        if ($relative === $policySite) {
            continue;
        }

        expect(preg_match('/salary/i', file_get_contents($absolute)))->toBe(0,
            "{$relative} mentions salary — WF-15 step 5: NO automatic salary deduction; the system records facts and never acts on them financially without a human, audited decision"
        );
    }

    // The policy is DOCUMENTED at the one writer that could ever act —
    // and that file contains no code path that could act on an employee's
    // pay (the only financial effect it owns is the explicit adjustment).
    $source = file_get_contents(base_path($policySite));

    expect($source)->toContain('NO automatic deduction path')
        ->toContain('WF-15 step 5')
        ->and(substr_count($source, '$this->ledger->post('))->toBe(1, 'exactly one ledger-post site: the explicit adjustment — no second financial effect exists');
});
