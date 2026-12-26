<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * TransferDiscrepancyService::resolve() (WF-21, Session 7.6) AFTER the
 * resolution commits. Documentation-first on the pre-carried columns
 * (decision 8) — the original row's garment lists are never mutated.
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class TransferDiscrepancyResolved
{
    use Dispatchable;

    public function __construct(
        public readonly int $discrepancyId,
        public readonly int $transferRequestId,
        public readonly int $resolvedBy,
        public readonly string $decision,
    ) {}
}
