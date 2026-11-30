<?php

namespace App\Modules\Returns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by ReturnService::reject() AFTER the rejection transaction
 * commits (ADR-021 discipline). A rejected return must leave a durable
 * record — why the refund was refused, by whom (docs/19 §3.7 decision 11;
 * the side exit of the two-phase refund state machine).
 *
 * Carries ids + the rejection reason (not models). A rejected return
 * NEVER changes stock (the restore fires only at completion).
 */
class ReturnRejected
{
    use Dispatchable;

    public function __construct(
        public readonly int $returnId,
        public readonly ?int $rejectedBy,
        public readonly string $reason,
    ) {}
}
