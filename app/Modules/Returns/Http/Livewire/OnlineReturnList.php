<?php

namespace App\Modules\Returns\Http\Livewire;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * OnlineReturnList — server-side paginated list of ONLINE returns (WF-11;
 * Session 5.7, docs/19 §Session 5.7 deliverable 1 — the 4.4/5.5 list
 * pattern over a channel-scoped data shape).
 *
 * THE NAV DECISION (recorded, deliverable 1): a DEDICATED /returns/online
 * list, not a filter on the physical returns list. The online list carries
 * the WF-11 story the physical list's semantics cannot: the PATH badge
 * (A/B), the refund-held state ("waiting for courier settlement — money is
 * with the courier"), the zero-refund routing story, and — decisively — the
 * Path B original-branch scoping, which HasBranchScope cannot express (a
 * Path B return's processing branch is the ONLINE channel; the branch that
 * must refund it discovers it here).
 *
 * SCOPE (docs/19 §3.5 + the recorded decision):
 *  - main_branch_admin: every online return;
 *  - online roles (is_online_channel): the returns processed at THEIR
 *    channel (the processing branch);
 *  - physical branch roles (supervisor + salesperson): the online returns
 *    whose items route back to THEIR branch (the Path B legs — the refund
 *    the branch owes the customer). Everyone else's online returns are
 *    invisible. Salespeople see them read-only (the policy blocks the
 *    branch-refund action; processBranchRefund is return.approve.*).
 *
 * DATE SEMANTICS (ADR-018, the 3.12.8/4.4/5.5 pattern): the list is an
 * aggregate operations window, so NON-ADMIN roles are pinned to TODAY —
 * the date inputs are disabled and the server IGNORES any crafted
 * (stale-widened) Livewire update. Single-return discovery is any date
 * through the return-NUMBER lookup below — ADR-018's transactional-search
 * boundary (the Path B return created days ago is found by number, never
 * by widening the aggregate window).
 *
 * THE RETURN-NUMBER LOOKUP (deliverable 2's discovery path): a branch
 * supervisor receives a route-back transfer whose notes name the return
 * ("Route-back for online return RET-…"); typing the number here redirects
 * to the return view — ONE record, any date, data-scoped by
 * ReturnPolicy::viewData (an unrelated branch's return stays invisible).
 *
 * Performance: eager-loaded customer/staff/branch/order + withCount — no
 * N+1 (query-count-proven in OnlineReturnUiTest). purchase_cost and
 * supplier data are structurally absent — the Returns module never reads
 * them.
 */
class OnlineReturnList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $phoneSearch = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    /** The transactional return-number lookup (single record, any date). */
    public string $returnNumberSearch = '';

    public string $lookupError = '';

    public function mount(): void
    {
        $this->authorize('viewAny', SalesReturn::class);

        // Non-admins start pinned to today (ADR-018). The admin starts
        // with the full history (no date bound).
        if (! auth()->user()?->hasRole('main_branch_admin')) {
            $today = now()->toDateString();
            $this->dateFrom = $today;
            $this->dateTo = $today;
        }
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingPhoneSearch(): void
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
        $this->phoneSearch = '';
        $this->lookupError = '';
        $this->resetPage();

        // Non-admins can never clear the date pins — today-only (ADR-018).
        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = '';
            $this->dateTo = '';
        }
    }

    /**
     * The transactional single-record lookup (ADR-018): the return NUMBER
     * → the return view. Any date, any permitted role; the DATA scope is
     * ReturnPolicy::viewData's (an unrelated branch's return renders the
     * not-found message — no existence leak).
     */
    public function lookupReturn(): void
    {
        $this->lookupError = '';

        $number = trim($this->returnNumberSearch);

        if ($number === '') {
            $this->lookupError = __('Enter a return number (e.g. RET-25-00012).');

            return;
        }

        /** @var SalesReturn|null $return */
        $return = SalesReturn::withoutBranchScope()
            ->where('return_type', SalesReturn::TYPE_ONLINE)
            ->where('return_number', $number)
            ->first();

        if (! $return) {
            $this->lookupError = __('No online return found with number :number.', ['number' => $number]);
            $this->returnNumberSearch = '';

            return;
        }

        if (! auth()->user()?->can('viewData', $return)) {
            // The data-scope decision (the 5.5 convention): a return the
            // actor may not see renders the SAME not-found message — no
            // existence leak.
            $this->lookupError = __('No online return found with number :number.', ['number' => $number]);
            $this->returnNumberSearch = '';

            return;
        }

        $this->returnNumberSearch = '';

        $this->redirect(route('returns.online.show', ['returnId' => $return->id]), navigate: true);
    }

    public function render()
    {
        $this->authorize('viewAny', SalesReturn::class);

        $user = auth()->user();
        $isAdmin = $user?->hasRole('main_branch_admin');

        // WITHOUT the branch global scope — the component owns the scoping:
        // a Path B return's processing branch is the ONLINE channel, and
        // the physical branch that must refund it would never match
        // HasBranchScope's branch_id pin (the recorded decision above).
        $query = SalesReturn::withoutBranchScope()
            ->with([
                'customer:id,phone,name',
                'processor:id,username,full_name',
                'branch:id,name,code,is_online_channel',
                'originalOnlineOrder:id,order_number,status,payment_method,payment_status',
                // The row-state derivation reads the items' order-item
                // statuses (Path B routing) — bounded per page, no N+1.
                'items.onlineOrderItem:id,status',
            ])
            ->withCount('items')
            ->where('return_type', SalesReturn::TYPE_ONLINE);

        if ($isAdmin) {
            // Admin sees every online return.
        } elseif ($user?->is_online_channel) {
            // Online roles: their channel's returns (the processing branch).
            $query->where('branch_id', $user->assigned_branch_id);
        } else {
            // Physical branch roles: the Path B legs sourced at their
            // branch (the refund they may owe). Salespeople see the same
            // records read-only — the actions are policy-blocked.
            $query->whereHas('items', function (Builder $q) use ($user) {
                $q->whereHas('onlineOrderItem', fn (Builder $sub) => $sub->where('source_branch_id', $user?->assigned_branch_id));
            });
        }

        if ($this->statusFilter !== '') {
            $query->where('refund_status', $this->statusFilter);
        }

        $term = trim($this->phoneSearch);

        if ($term !== '') {
            $normalized = app(CustomerService::class)->normalizePhone($term);
            $query->whereHas('customer', fn (Builder $q) => $q->where('phone', 'ILIKE', "%{$normalized}%"));
        }

        // Date-range window (ADR-018). For non-admins the submitted values
        // are IGNORED — the server pins the window to today, so a crafted
        // Livewire update cannot widen the view (the 3.12.8/4.4/5.5
        // pattern). The aggregate window is today; the single-record
        // lookup above is any date.
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        $returns = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(25);

        // THE PATH per row (one bounded query for the page — the 4.9
        // SELECT-flatness rule, no per-row N+1): the durable audit record
        // names the path (complete_path_a / complete_path_b / route_back).
        $pathActions = AuditLog::query()
            ->where('reference_type', 'return')
            ->whereIn('reference_id', $returns->getCollection()->pluck('id'))
            ->whereIn('action', ['online_return.complete_path_a', 'online_return.complete_path_b', 'online_return.route_back'])
            ->get(['reference_id', 'action']);

        $paths = [];

        foreach ($returns->getCollection() as $row) {
            $actions = $pathActions->where('reference_id', $row->id)->pluck('action');

            $paths[$row->id] = $actions->contains('online_return.complete_path_a') ? 'A'
                : ($actions->contains('online_return.complete_path_b') ? 'B'
                    : ($actions->contains('online_return.route_back') ? 'B — routed' : null));
        }

        return view('livewire.returns.online.list', [
            'returns' => $returns,
            'paths' => $paths,
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }

    /**
     * The list row's derived display state (the OnlineReturnView's
     * refund-held rule, mirrored — the view remains the authority). A
     * refund-held row shows the plain-language hold instead of a bare
     * "approved".
     */
    public function rowState(SalesReturn $return): string
    {
        if ($return->refund_status === SalesReturn::REFUND_STATUS_APPROVED) {
            $order = $return->originalOnlineOrder;

            if ($order
                && (float) $return->total_refund_amount > 0
                && $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD
                && $order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_SETTLED) {
                return 'refund-held';
            }

            // Path B stage 1: routed, the branch refund pending.
            $routed = $return->items->contains(fn ($item) => $item->onlineOrderItem?->status === OnlineOrderItem::STATUS_RETURNED);

            return $routed ? 'routed' : 'approved';
        }

        return (string) $return->refund_status;
    }
}
