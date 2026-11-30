<?php

namespace App\Modules\Returns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by ReturnService::complete() AFTER the completion transaction
 * commits (ADR-021 discipline). Completion is where the refund is done —
 * the garment restore (return_from_customer) and any cash movement are
 * atomic with THIS state change (docs/19 §3.7 decisions 11 + 14).
 *
 * Carries ids + counts (not models). replacementSaleInvoiceId is non-null
 * only for exchanges (docs/20 §4.1 crux A — Session 5.4).
 */
class ReturnCompleted
{
    use Dispatchable;

    public function __construct(
        public readonly int $returnId,
        public readonly int $itemCount,
        public readonly float $totalRefundAmount,
        public readonly ?int $replacementSaleInvoiceId = null,
    ) {}
}
