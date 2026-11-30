<?php

namespace App\Modules\DamagedStock\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by DamageService::decideDisposition() AFTER the disposition
 * transaction commits (ADR-021 discipline — Session 5.3's flow; the event
 * class and payload contract are the Session 5.1 surface).
 *
 * Carries ids + the decision (not models). Covers every admin disposition
 * outcome (send_to_main / repair / return_to_supplier / clearance /
 * keep_damaged / dispose) AND the supplier-rejection re-disposition
 * (rejected_by_supplier — the same row re-decisioned, docs/20 §4.4 crux D).
 */
class DamageDispositionDecided
{
    use Dispatchable;

    public function __construct(
        public readonly int $reportId,
        public readonly string $disposition,
        public readonly ?int $decidedBy,
    ) {}
}
