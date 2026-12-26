<?php

namespace App\Modules\Purchasing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by SupplierPaymentService::confirm() AFTER the confirm
 * transaction commits (6.6 — ADR-021; declared in 6.1 per docs/23
 * §Session 6.1 deliverable 4). Confirm is the MONEY event: the
 * outstanding decrement + ONE `supplier_payment` debit on the MAIN
 * branch cash account (docs/23 §3.7 decision 10). Credit notes
 * (negative payments) confirm through the same event with
 * cashPosted = false (no cash row — no money physically moves).
 */
class SupplierPaymentConfirmed
{
    use Dispatchable;

    public function __construct(
        public readonly int $paymentId,
        public readonly string $paymentNumber,
        public readonly int $supplierId,
        public readonly float $amount,
        public readonly int $confirmedBy,
        public readonly bool $cashPosted,
    ) {}
}
