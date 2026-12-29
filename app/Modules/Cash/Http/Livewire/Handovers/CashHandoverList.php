<?php

namespace App\Modules\Cash\Http\Livewire\Handovers;

use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashQueryService;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CashHandoverList — the handover list, scoped by authority (Session 6.7,
 * docs/23 §Session 6.7 deliverable 1). ZERO business logic: a scoped read
 * through the policy + the query service.
 *
 * Three audiences, one screen (the §3.5 read scoping — no new tokens):
 *  - a SALESPERSON (initiate token) sees THEIR OWN handovers and their
 *    current balance (the WF-13 step 1c display lives here and on the
 *    initiate form);
 *  - a SUPERVISOR (receive token) sees their BRANCH's handovers — the
 *    pending ones addressed to them are the receive queue (highlighted);
 *  - the ADMIN sees every branch's rows (the all-branch operational view).
 *
 * ADR-018 (the CourierSettlementList pattern): non-admins are pinned to
 * TODAY — their date inputs are disabled and the server IGNORES crafted
 * Livewire updates; the admin may query an arbitrary range. Today-pinned
 * because a handover is an operational document (the queue is "what is
 * open now"), not a transactional search.
 *
 * THE "WAITING FOR YOU TO COUNT" PANEL + THE QUICK COUNT (the owner's
 * report, 2026-12-29: hand-over and closing "seem confusing", users should
 * not "feel hassle"): the counter finds the handover they are addressed to
 * at the top of THIS screen and counts it right there — one box, one
 * confirm — without opening the document. The money path is the SAME
 * CashHandoverService::receive() the detail screen calls (dual confirmation
 * under the row lock, nothing bypassed); only the trip is shorter.
 *
 * The data scope: a token holder (cash.handover.receive) sees the branch's
 * rows; any OTHER user sees their own rows PLUS the rows addressed to them
 * — since the owner's decision that any active colleague may count, the
 * addressed counter must be able to find the handover.
 *
 * Performance: eager-loaded participants + branch; 25/page (docs/06 §6.3).
 * No supplier or cost data exists anywhere in this module.
 */
class CashHandoverList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    /** @var array<int, string> the counted amount per pending handover — the quick count (keyed by handover id) */
    public array $counted = [];

    /** What the last quick count made true — shown until the next one. */
    public ?string $notice = null;

    /** The service's named refusal from the quick count — rendered verbatim. */
    public ?string $countError = null;

    public function mount(): void
    {
        if (! auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = $this->dateTo = now()->toDateString();
        }
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->statusFilter = '';
        $this->resetPage();

        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = $this->dateTo = '';
        }
    }

    /**
     * The quick count — the same service call as the detail screen's
     * receiveHandover(), from the list. On a match or a mismatch the money
     * has moved; the screen says what is now true for both people.
     */
    public function quickReceive(int $handoverId)
    {
        $handover = CashHandover::query()->whereKey($handoverId)->firstOrFail();

        $this->authorize('receive', $handover);
        $this->notice = null;
        $this->countError = null;

        try {
            [$updated, $outLeg] = app(CashHandoverService::class)->receive(
                $handover,
                auth()->user(),
                (float) ($this->counted[$handoverId] ?? ''),
                'counted from the hand-over list'
            );
        } catch (CashHandoverException $e) {
            $this->countError = $e->getMessage();

            return;
        }

        unset($this->counted[$handoverId]);

        $giver = $updated->fromUser?->full_name ?? $updated->fromUser?->username ?? '—';
        $leftWithGiver = (float) $outLeg->balance_after;

        $this->notice = $leftWithGiver > 0
            ? __('You counted :counted from :giver — it is in the branch drawer now. :left is still in :giver\'s cash box; they can hand it over any time.', [
                'counted' => number_format((float) $updated->supervisor_entered_amount, 2),
                'giver' => $giver,
                'left' => number_format($leftWithGiver, 2),
            ])
            : __('You counted :counted from :giver — it is in the branch drawer now, and :giver\'s cash box is empty.', [
                'counted' => number_format((float) $updated->supervisor_entered_amount, 2),
                'giver' => $giver,
            ]);
    }

    public function render()
    {
        $this->authorize('viewAny', CashHandover::class);

        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');
        $seesBranchQueue = $user->can('cash.handover.receive');

        $query = CashHandover::query()
            ->with(['fromUser:id,username,full_name', 'toUser:id,username,full_name', 'branch:id,name,code'])
            ->orderByDesc('id');

        // The DATA scope (the policy owns the token; this is the scoping).
        if (! $isAdmin) {
            $query->where(function ($rows) use ($user, $seesBranchQueue) {
                $rows->where('from_user_id', $user->id);

                if ($seesBranchQueue) {
                    $rows->orWhere('branch_id', $user->assigned_branch_id);
                } else {
                    // The any-colleague counter: the rows addressed to them.
                    $rows->orWhere('to_user_id', $user->id);
                }
            });
        }

        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }

        // ADR-018: non-admins pinned to today server-side.
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        $handovers = $query->paginate(25);

        // The counter's queue: pending handovers addressed to this user,
        // today — listed at the top with the quick count.
        $waitingForMe = $user->can('receive', CashHandover::class) && ! $isAdmin
            ? CashHandover::query()
                ->where('status', CashHandover::STATUS_PENDING)
                ->where('to_user_id', $user->id)
                ->where('branch_id', $user->assigned_branch_id)
                ->whereBetween('created_at', [now()->toDateString().' 00:00:00', now()->toDateString().' 23:59:59'])
                ->with(['fromUser:id,username,full_name'])
                ->orderBy('id')
                ->get()
            : collect();

        return view('livewire.cash.handovers.list', [
            'handovers' => $handovers,
            'dateFilterLocked' => ! $isAdmin,
            'myBalance' => app(CashQueryService::class)->salespersonBalance($user),
            'canInitiate' => $user->can('cash.handover.initiate'),
            'canReceive' => $seesBranchQueue,
            'isReceiver' => $user->can('receive', CashHandover::class),
            'isAdmin' => $isAdmin,
            'waitingForMe' => $waitingForMe,
        ])->layout('layouts.app');
    }
}
