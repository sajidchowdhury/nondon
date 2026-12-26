<?php

namespace App\Modules\Expenses\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by ExpenseService::reject() AFTER the rejection transaction
 * commits (6.5 — ADR-021; declared in 6.1). Rejection records the reason
 * and moves NO money.
 */
class ExpenseRejected
{
    use Dispatchable;

    public function __construct(
        public readonly int $expenseId,
        public readonly string $expenseNumber,
        public readonly int $branchId,
        public readonly float $amount,
        public readonly int $rejectedBy,
        public readonly string $reason,
    ) {}
}
