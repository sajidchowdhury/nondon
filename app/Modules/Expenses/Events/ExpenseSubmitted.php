<?php

namespace App\Modules\Expenses\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by ExpenseService::submit() AFTER the submission transaction
 * commits (6.5 — ADR-021; declared in 6.1 per docs/23 §Session 6.1
 * deliverable 4). Submission creates a PENDING row — NO cash moves (the
 * approval is the money event).
 */
class ExpenseSubmitted
{
    use Dispatchable;

    public function __construct(
        public readonly int $expenseId,
        public readonly string $expenseNumber,
        public readonly int $branchId,
        public readonly float $amount,
        public readonly int $submittedBy,
    ) {}
}
