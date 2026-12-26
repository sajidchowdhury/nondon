<?php

namespace App\Modules\Cash\Http\Livewire\Closings;

use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Services\CashQueryService;
use Livewire\Component;

/**
 * CashClosingView — the immutable closing document (Session 6.7). ZERO
 * business logic: the three money facts as stored (never recomputed — the
 * closing is a snapshot, ADR-028), the GENERATED difference, the submitter,
 * the resolution panel once 6.4 resolved it, and — for a viewer who may see
 * the branch's account — the link to that day's ledger replay (the
 * investigation surface; the replay allows any date, ADR-018).
 */
class CashClosingView extends Component
{
    public CashClosing $closing;

    public function mount(CashClosing $closing): void
    {
        $this->authorize('view', $closing);

        $this->closing = $closing->load(['branch:id,name,code', 'submitter:id,username,full_name', 'investigator:id,username,full_name']);
    }

    public function render()
    {
        $user = auth()->user();

        $ledgerAccount = null;
        $ledgerAccountId = null;

        try {
            $ledgerAccount = app(CashQueryService::class)->closingAccountFor($this->closing->branch);
            $ledgerAccountId = $user->can('view', $ledgerAccount) ? $ledgerAccount->id : null;
        } catch (CashClosingException) {
            // a branch without a closing account — no ledger link
        }

        return view('livewire.cash.closings.view', [
            'differenceTone' => (float) $this->closing->discrepancy === 0.0 ? 'emerald' : ((float) $this->closing->discrepancy < 0 ? 'red' : 'amber'),
            'ledgerAccountId' => $ledgerAccountId,
        ])->layout('layouts.app');
    }
}
