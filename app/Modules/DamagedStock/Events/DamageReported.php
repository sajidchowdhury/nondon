<?php

namespace App\Modules\DamagedStock\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by DamageService::reportDamage() AFTER the report transaction
 * commits (ADR-021 discipline — Session 5.2's flow; the event class and
 * payload contract are the Session 5.1 surface).
 *
 * Carries ids (not models). The report commits the IMMEDIATE SALE BLOCK —
 * by the time this event fires, the garment is damaged at the reporting
 * branch (the widened damage_report movement, Session 5.2) and POS
 * checkout can no longer take it.
 */
class DamageReported
{
    use Dispatchable;

    public function __construct(
        public readonly int $reportId,
        public readonly int $garmentId,
        public readonly int $branchId,
    ) {}
}
