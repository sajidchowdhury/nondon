<?php

namespace App\Modules\Purchasing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by SupplierPaymentService::reverse() AFTER the reversal
 * transaction commits (6.6 — ADR-021; declared in 6.1). Reversal is the
 * append-only counter-row (a supplier_payment CREDIT referencing the
 * reversed payment); the original row's status flips to reversed, never
 * deleted (WF-23 step 9).
 *
 * Session 6.6 amendment: `counterRowId` is NULLABLE — a CREDIT NOTE's
 * reversal writes no cash row (the original moved no money), so there is
 * no counter-row to point at; `amount` is the original payment's SIGNED
 * amount in both cases (the reversal's outstanding effect is the opposite
 * of what the original did).
 */
class SupplierPaymentReversed
{
    use Dispatchable;

    public function __construct(
        public readonly int $paymentId,
        public readonly string $paymentNumber,
        public readonly ?int $counterRowId,
        public readonly float $amount,
        public readonly int $reversedBy,
    ) {}
}
