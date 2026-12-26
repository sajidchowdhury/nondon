<?php

namespace App\Modules\Cash\Http\Livewire\Discrepancies;

use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Services\CashQueryService;
use Livewire\Component;

/**
 * CashDiscrepancyQueue — the Main Branch Admin's review queue (WF-15 step
 * 1, Session 6.7). ZERO business logic: CashQueryService::pendingResolutions()
 * (closings with a non-zero discrepancy in submitted/investigating + the
 * open handover mismatches), each row linking to its resolution screen.
 *
 * ADR-018: the queue is the admin's OPERATIONAL surface — the admin is the
 * one role the date rule never pins, and an open item from an earlier day is
 * still open work, so every pending item is listed (oldest first). The
 * ledger replay inside each resolution screen is the TRANSACTIONAL SEARCH
 * (any date). Admin-only by the policy (cash.discrepancy.resolve — ADR-009).
 */
class CashDiscrepancyQueue extends Component
{
    public function render()
    {
        $this->authorize('resolveDiscrepancy', CashClosing::class);

        $queue = app(CashQueryService::class)->pendingResolutions();

        return view('livewire.cash.discrepancies.queue', [
            'closings' => $queue['closings'],
            'handovers' => $queue['handovers'],
        ])->layout('layouts.app');
    }
}
