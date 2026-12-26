<?php

use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Contracts\Console\Kernel;

/**
 * Race-C child for tests/Concurrency/CashClosingConcurrencyTest.php.
 *
 * A SEPARATE PHP process with its OWN PDO sessions — never a fork (a
 * forked child shares the parent's libpq sockets and its exit sends a
 * Terminate that kills the parent's connections). It bootstraps the app,
 * runs exactly ONE CashClosingService::submit() and prints a JSON outcome.
 *
 * argv: branch_id supervisor_id closing_date
 * stdout: {"ok": true, "id": …} | {"ok": false, "class": …, "message": …}
 */

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

[, $branchId, $supervisorId, $closingDate] = $argv;

try {
    $closing = app(CashClosingService::class)->submit(
        Branch::findOrFail((int) $branchId),
        User::findOrFail((int) $supervisorId),
        (string) $closingDate,
        0.0,
    );

    echo json_encode(['ok' => true, 'id' => $closing->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'class' => get_class($e), 'message' => $e->getMessage()]);
}
