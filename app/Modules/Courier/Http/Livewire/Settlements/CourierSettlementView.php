<?php

namespace App\Modules\Courier\Http\Livewire\Settlements;

use App\Modules\Courier\Models\CourierSettlement;
use Livewire\Component;

/**
 * CourierSettlementView — the settlement detail (WF-16 step 5 "unmatched/
 * disputed lines remain visible for investigation", Session 4.8): the
 * header (recomputed totals, credited net, reconciler), every line with
 * its match status and linked order, and the discrepancy flag.
 *
 * THIN OVER THE MODEL: no actions here — a confirmed settlement is a
 * finished document (confirmed exactly once; 'disputed'/'adjusted' are
 * the later investigation outcomes, Phase 9 reporting — @deferred).
 *
 * Authorization: policy view (courier.settlement.reconcile — online
 * supervisor + admin only). purchase_cost / supplier data structurally
 * absent.
 */
class CourierSettlementView extends Component
{
    public CourierSettlement $settlement;

    public function mount(CourierSettlement $settlement): void
    {
        $this->settlement = $settlement;
    }

    public function render()
    {
        $this->authorize('view', $this->settlement);

        // Eager-load the investigation surface: every line with its
        // resolved order (number + payment status) and the credited
        // account — bounded (lines are per-settlement), no N+1.
        $this->settlement->load([
            'lines.order:id,order_number,payment_status,total_amount',
            'cashAccount.branch:id,name',
            'reconciler:id,username,full_name',
        ]);

        $disputedLineCount = $this->settlement->lines
            ->whereIn('match_status', [
                CourierSettlement::MATCH_UNMATCHED,
                CourierSettlement::MATCH_SHORT,
                CourierSettlement::MATCH_EXCESS,
                CourierSettlement::MATCH_DUPLICATE,
            ])
            ->count();

        return view('livewire.courier.settlements.view', [
            'matchLabels' => CourierSettlement::matchStatusLabels(),
            'disputedLineCount' => $disputedLineCount,
        ])->layout('layouts.app');
    }
}
