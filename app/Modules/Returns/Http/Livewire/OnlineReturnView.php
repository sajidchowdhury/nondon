<?php

namespace App\Modules\Returns\Http\Livewire;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Courier\Models\CashAccount;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Transfers\Models\TransferRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * OnlineReturnView — the WF-11 return detail with the path badge, the
 * per-state role-gated actions and the refund-held surfacing (Session 5.7,
 * docs/19 §Session 5.7 deliverables 1 + 2 — the 5.5 ReturnView pattern over
 * the 5.6 core).
 *
 * THIN OVER THE SERVICES (the 4.4/5.5 rule): approve → approveOnlineReturn;
 * the Path A completion → completeOnlineReturnPathA; the Path B routing →
 * completeOnlineReturnPathB; the Path B branch refund →
 * processOriginalBranchRefund. The component owns ONLY the presentation:
 * which buttons render (policy × state × derivation), the refund modals
 * (the reference field appears exactly when the selected rail's
 * requires_reference is true — the service re-enforces), the COD
 * refund-held explanation in plain language, the ADVISORY balance check
 * (the service never refuses a Path A debit for balance — ADR-025's
 * minimal-cash rule; the advisory lives HERE), and the two-legged ledger
 * summary shown before the Path B refund confirmation (the branch's debit
 * + the online channel's reimbursement credit, per source-branch portion).
 *
 * BINDING WITHOUT THE BRANCH GLOBAL SCOPE: this is the ONLY surface that
 * must show an online return to the ORIGINAL BRANCH (the Path B refund
 * processor) — HasBranchScope pins every non-admin to their own
 * branch_id, and a Path B return's processing branch is the ONLINE
 * channel, so route-model binding would 404 the branch that needs the
 * screen. The component binds manually (withoutBranchScope) and re-checks
 * the DATA scope through ReturnPolicy::viewData — extended in 5.7 so a
 * branch sees exactly the online returns whose items route back to it; an
 * unrelated branch finds the return INVISIBLE (the same not-found/404
 * semantics as the physical view, no existence leak).
 *
 * THE PATH BADGE (derived from the durable audit record — the 5.5 pattern
 * of locating composed facts by their audit rows): completed + the
 * complete_path_a audit → Path A; completed + complete_path_b → Path B;
 * approved + the route_back audit → "Path B in progress"; otherwise the
 * refund-state badge speaks (pending/approved/completed/rejected).
 *
 * THE REFUND-HELD RULE (the COD gate, decision 5): an approved return on a
 * COD order whose payment_status ≠ cod_settled with a positive refund is
 * HELD — the view renders the plain-language explanation ("waiting for
 * courier settlement — money is with the courier") instead of the Path A
 * button. Path B ROUTING stays available (routing moves garments, not
 * money); the branch refund is held by the same gate at the branch (the
 * service's own message surfaces verbatim if attempted).
 *
 * purchase_cost and supplier data are structurally absent — the Returns
 * module never reads them.
 */
class OnlineReturnView extends Component
{
    public SalesReturn $return;

    // -- Refund (Path A completion) modal --
    public bool $showRefundModal = false;

    public string $refundMethod = 'cash';

    public string $refundReference = '';

    public array $refundErrors = [];

    // -- Path B routing confirmation --
    public bool $showRouteModal = false;

    public array $routeErrors = [];

    // -- Path B original-branch refund modal --
    public bool $showBranchRefundModal = false;

    public string $branchRefundMethod = 'cash';

    public string $branchRefundReference = '';

    public array $branchRefundErrors = [];

    public string $actionError = '';

    public string $actionSuccess = '';

    public function mount(int $returnId): void
    {
        // Manual binding WITHOUT the branch scope (see the class docblock).
        /** @var SalesReturn|null $found */
        $found = SalesReturn::withoutBranchScope()->find($returnId);

        if (! $found || $found->return_type !== SalesReturn::TYPE_ONLINE) {
            abort(404);
        }

        $this->authorize('view', $found);

        // The DATA scope decision — an unrelated branch finds the return
        // invisible (404, the 5.5 convention; no existence leak).
        if (! auth()->user()?->can('viewData', $found)) {
            abort(404);
        }

        $this->return = $found;
    }

    /** The active payment methods (the refund rails). */
    public function refundMethods()
    {
        return PaymentMethod::query()->active()->orderBy('id')->get(['id', 'name', 'display_name', 'requires_reference', 'is_cash_method']);
    }

    public function updatedRefundMethod(): void
    {
        $this->refundErrors = [];
    }

    public function updatedBranchRefundMethod(): void
    {
        $this->branchRefundErrors = [];
    }

    /*
    |--------------------------------------------------------------------------
    | WF-11 step 6a — approve (the online limit surface)
    |--------------------------------------------------------------------------
    */

    public function approve(OnlineReturnService $service): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            $return = $service->approveOnlineReturn($this->return->fresh(), auth()->user());
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // The NAMED above-limit escalation ("requires Main Branch Admin
            // approval") surfaces verbatim — a workflow step, not a 403.
            foreach ($e->errors() as $messages) {
                foreach ((array) $messages as $message) {
                    $this->actionError = $message;
                }
            }

            return;
        }

        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number approved — choose the completion path.', ['number' => $this->return->return_number]);
    }

    /*
    |--------------------------------------------------------------------------
    | Path A — refund now from the online channel, then route back
    |--------------------------------------------------------------------------
    */

    public function openRefund(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->refundErrors = [];
        $this->refundMethod = 'cash';
        $this->refundReference = '';
        $this->showRefundModal = true;
    }

    public function closeRefund(): void
    {
        $this->showRefundModal = false;
        $this->refundErrors = [];
    }

    public function completePathA(OnlineReturnService $service): void
    {
        $this->actionError = '';
        $this->refundErrors = [];

        try {
            $return = $service->completeOnlineReturnPathA(
                $this->return->fresh(),
                auth()->user(),
                $this->refundMethod,
                $this->refundReference !== '' ? $this->refundReference : null,
            );
        } catch (AuthorizationException $e) {
            $this->showRefundModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim into the modal (the named
            // COD hold, the rail reference rule, the garment drift).
            $this->refundErrors = $e->errors();

            return;
        }

        $this->showRefundModal = false;
        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number completed via Path A — the refund left the online-channel account and the garments are routed home.', ['number' => $this->return->return_number]);
    }

    /*
    |--------------------------------------------------------------------------
    | Path B stage 1 — route the garments back WITHOUT refunding
    |--------------------------------------------------------------------------
    */

    public function openRoute(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->routeErrors = [];
        $this->showRouteModal = true;
    }

    public function closeRoute(): void
    {
        $this->showRouteModal = false;
        $this->routeErrors = [];
    }

    public function routeBack(OnlineReturnService $service): void
    {
        $this->actionError = '';
        $this->routeErrors = [];

        try {
            $return = $service->completeOnlineReturnPathB($this->return->fresh(), auth()->user());
        } catch (AuthorizationException $e) {
            $this->showRouteModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim (the garment drift, the
            // fiscal-year gate).
            $this->routeErrors = collect($e->errors())->flatten()->filter()->values()->all();

            return;
        }

        $this->showRouteModal = false;
        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number routed to the original branch(es) — the refund completes there after the transfer receive.', ['number' => $this->return->return_number]);
    }

    /*
    |--------------------------------------------------------------------------
    | Path B stage 2 — the original-branch refund (the two-legged entry)
    |--------------------------------------------------------------------------
    */

    public function openBranchRefund(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->branchRefundErrors = [];
        $this->branchRefundMethod = 'cash';
        $this->branchRefundReference = '';
        $this->showBranchRefundModal = true;
    }

    public function closeBranchRefund(): void
    {
        $this->showBranchRefundModal = false;
        $this->branchRefundErrors = [];
    }

    public function processBranchRefund(OnlineReturnService $service): void
    {
        $this->actionError = '';
        $this->branchRefundErrors = [];

        try {
            $return = $service->processOriginalBranchRefund(
                $this->return->fresh(),
                auth()->user(),
                $this->branchRefundMethod,
                $this->branchRefundReference !== '' ? $this->branchRefundReference : null,
            );
        } catch (AuthorizationException $e) {
            $this->showBranchRefundModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim (the arrival gate, the COD
            // hold at the branch, the above-limit escalation).
            $this->branchRefundErrors = $e->errors();

            return;
        }

        $this->showBranchRefundModal = false;
        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number completed via Path B — the branch refunded the customer and the online channel was reimbursed.', ['number' => $this->return->return_number]);
    }

    /*
    |--------------------------------------------------------------------------
    | Render + derivations
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $this->authorize('view', $this->return);

        if (! auth()->user()?->can('viewData', $this->return)) {
            abort(404);
        }

        $return = $this->return->fresh([
            'items.garment:id,barcode,fiscal_year_serial,current_status,current_branch_id',
            'items.onlineOrderItem:id,online_order_id,garment_id,product_id,product_size_id,source_branch_id,status,final_price',
            'items.onlineOrderItem.product:id,code,name',
            'items.onlineOrderItem.productSize:id,size_label',
            'items.onlineOrderItem.sourceBranch:id,code,name',
            'branch:id,name,code,is_online_channel',
            'customer:id,phone,name',
            'processor:id,username,full_name',
            'approver:id,username,full_name',
            'originalOnlineOrder:id,order_number,status,payment_method,payment_status,courier_tracking_number,delivered_at',
        ]);

        $order = $return->originalOnlineOrder;

        // ── The path derivation (the audit record — see the docblock) ─────
        $pathAudits = AuditLog::query()
            ->where('reference_type', 'return')
            ->where('reference_id', $return->id)
            ->whereIn('action', ['online_return.route_back', 'online_return.complete_path_a', 'online_return.complete_path_b'])
            ->pluck('action');

        $routed = $pathAudits->contains('online_return.route_back');
        $completedViaA = $pathAudits->contains('online_return.complete_path_a');
        $completedViaB = $pathAudits->contains('online_return.complete_path_b');

        $pathLabel = null;

        if ($completedViaA) {
            $pathLabel = 'A';
        } elseif ($completedViaB) {
            $pathLabel = 'B';
        } elseif ($routed) {
            $pathLabel = 'B — routed';
        }

        // ── THE REFUND-HELD RULE (the COD gate, plain language) ───────────
        $refundHeld = $return->isApproved()
            && (float) $return->total_refund_amount > 0
            && $order
            && $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD
            && $order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_SETTLED;

        // ── THE ADVISORY BALANCE CHECK (ADR-025: the service never refuses
        //    a Path A debit for balance; the advisory lives here) ─────────
        $onlineAccount = CashAccount::where('account_type', CashAccount::TYPE_ONLINE_CHANNEL)->first();
        $onlineBalance = $onlineAccount ? (float) $onlineAccount->current_balance : null;
        $balanceShortfall = null;

        if ($return->isApproved() && ! $routed && ! $refundHeld && $onlineBalance !== null) {
            $short = (float) $return->total_refund_amount - $onlineBalance;

            if ($short > 0) {
                $balanceShortfall = $short;
            }
        }

        // ── The route-back transfers (the garment-routing story) ─────────
        $routeBackTransfers = TransferRequest::query()
            ->with(['toBranch:id,code,name'])
            ->where('notes', 'like', '%'.$return->return_number.'%')
            ->orderBy('id')
            ->get();

        // ── The auto-created damage reports (the defective composition —
        //    the ONLINE description prefix; the physical view's pattern
        //    does not match online returns) ───────────────────────────────
        $damageReports = DamageReport::query()
            ->with('garment:id,barcode')
            ->where('damage_description', 'like', '%from online return '.$return->return_number.':%')
            ->orderBy('id')
            ->get();

        // ── The cash rows (Path A: the online debit; Path B: the
        //    two-legged pair per portion) ────────────────────────────────
        $cashRows = CashTransaction::query()
            ->with('account:id,account_type,branch_id')
            ->where('reference_type', CashTransaction::REFERENCE_TYPE_RETURN)
            ->where('reference_id', $return->id)
            ->orderBy('id')
            ->get();

        // ── The two-legged ledger summary (the Path B confirmation modal's
        //    preview — per source-branch portion) ────────────────────────
        $portions = [];

        foreach ($return->items as $item) {
            $branchId = (int) ($item->onlineOrderItem?->source_branch_id ?? 0);
            $portions[$branchId] = round(($portions[$branchId] ?? 0) + (float) $item->refund_amount, 2);
        }

        // ── The presentation guards (the service re-enforces everything
        //    under the locks — these flags render the right buttons) ─────
        $user = auth()->user();

        return view('livewire.returns.online.view', [
            'return' => $return,
            'order' => $order,
            'pathLabel' => $pathLabel,
            'routed' => $routed,
            'refundHeld' => $refundHeld,
            'zeroRefund' => (float) $return->total_refund_amount === 0.0,
            'onlineBalance' => $onlineBalance,
            'balanceShortfall' => $balanceShortfall,
            'routeBackTransfers' => $routeBackTransfers,
            'damageReports' => $damageReports,
            'cashRows' => $cashRows,
            'portions' => $portions,
            'approvalLimit' => SalesReturn::refundApprovalLimit(),
            'canApprove' => $return->isPending() && ($user?->can('online.refund.approve.limited') || $user?->can('return.approve.unlimited')),
            'canCompletePathA' => $return->isApproved() && ! $routed && ! $refundHeld && (bool) $user?->can('completeOnline', $return),
            'canRoutePathB' => $return->isApproved() && ! $routed && (bool) $user?->can('completeOnline', $return),
            'canProcessBranchRefund' => $return->isApproved() && $routed && (bool) $user?->can('processBranchRefund', $return),
        ])->layout('layouts.app');
    }
}
