<?php

namespace App\Modules\Expenses\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by ExpenseService::approve() AFTER the approval transaction
 * commits (6.5 — ADR-021; declared in 6.1). The approval IS the money
 * event: ONE `expense` debit on the branch account inside the committed
 * transaction (not balance-gated per ADR-025).
 */
class ExpenseApproved
{
    use Dispatchable;

    public function __construct(
        public readonly int $expenseId,
        public readonly string $expenseNumber,
        public readonly int $branchId,
        public readonly float $amount,
        public readonly int $approvedBy,
    ) {}
}
