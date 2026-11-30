<?php

namespace App\Modules\Returns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by ReturnService::initiate() AFTER the return-creation
 * transaction commits (ADR-021 discipline — listeners must never observe
 * uncommitted state; the contract is asserted by the Session 5.1
 * rolled-back-transaction test and consumed by 5.4's flow).
 *
 * Carries ids + counts (not models) so listeners that only need the fact
 * of initiation never trigger lazy loads. is_defective flags the
 * defective path, which composes the damage module (decision 2 — the
 * return restores the garment and the immediate damage report re-blocks
 * it).
 */
class ReturnInitiated
{
    use Dispatchable;

    public function __construct(
        public readonly int $returnId,
        public readonly int $itemCount,
        public readonly bool $isDefective,
    ) {}
}
