<?php

namespace App\Modules\Returns\Http\Livewire;

use App\Modules\Returns\Exceptions\AmbiguousSaleLookupException;
use App\Modules\Returns\Exceptions\OriginalSaleNotFoundException;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * ReturnInitiate — the WF-10 counter widget (Session 5.5, docs/19
 * §Session 5.5 deliverable 1).
 *
 * The lookup widget: phone / invoice number / barcode-scan input, the
 * candidate sale display (masked to authorization scope), item selection
 * with per-item defective marking, and the initiation call. THIN OVER THE
 * SERVICES (the 4.4 pattern): every eligibility, duplicate and branch rule
 * lives in ReturnService (5.4) — the component owns ONLY the presentation
 * and the lookup scoping described below. Service errors are flattened
 * verbatim into the widget (the 4.4 error pattern — named messages,
 * never paraphrased).
 *
 * LOOKUP SCOPING (deliverable 1 "candidate sale display masked to
 * authorization scope"):
 *  - the SERVICE is branch-scoped (ReturnService::findOriginalSale —
 *    cross-branch sales INVISIBLE per BRD §11.1);
 *  - the component adds the actor mask on top: a salesperson sees OWN
 *    sales (the sale they processed — docs/05 §4.1 "base selling, own
 *    activity"), a supervisor the whole branch, the admin everything at
 *    the acting branch;
 *  - NO date pinning on the lookup: ADR-018's transactional-search rule
 *    ("Salespersons and supervisors need to process returns for sales
 *    from prior days (within the 7-day return window)") — single-record
 *    lookup is any date for all roles; ADR-018's today-pinning applies to
 *    the aggregate LIST screens (ReturnList), not here.
 *
 *    PLAN-VS-REALITY NOTE (docs/19 §2 rule 2, recorded in the Session 5.5
 *    commit): the plan text "salesperson sees own+today" predates the
 *    ADR-018 reading — "today" would make every prior-day counter return
 *    impossible for the exact role the workflow names as the initiator.
 *    The mask is therefore own-sales ANY-date for the salesperson, and
 *    the date-pinning language stays with the aggregate list (where
 *    docs/05 §4.1's "own today-only activity" row applies). No test
 *    weakened — the plan note documents the corrected reading.
 *
 * DEFECTIVE MARKING (WF-10 step 5 "restockable or damaged"): per-item
 * checkboxes plus a per-item "defective" toggle; defective items flow
 * through as disposition 'damaged' and the 5.4 defective composition
 * auto-creates the damage report AT COMPLETION (visible on the return
 * view). The initiation itself never touches stock (the pending-document
 * rule).
 *
 * purchase_cost and supplier data are structurally absent — the Returns
 * module never reads them.
 */
class ReturnInitiate extends Component
{
    public string $lookup = '';

    /** The found original sale (masked to the actor's scope). */
    public ?SaleInvoice $sale = null;

    /** @var array<int, array{id: int, invoice_number: string, completed_at: ?string, total_amount: float, customer: ?string}> */
    public array $candidates = [];

    /** @var array<int, bool> garment_id => selected for return */
    public array $selected = [];

    /** @var array<int, bool> garment_id => defective marking */
    public array $defective = [];

    public string $reason = '';

    public string $lookupError = '';

    /** @var array<string, string> flattened service errors, keyed by field */
    public array $initiateErrors = [];

    public function mount(): void
    {
        $this->authorize('initiatePhysical', SalesReturn::class);
    }

    /** The acting user's branch (the POS convention — the counter's branch). */
    protected function branch()
    {
        return app()->bound('active.branch') ? app('active.branch') : auth()->user()?->assignedBranch;
    }

    /**
     * The actor mask (see the class docblock). The supervisor's own-branch
     * scope rides on the service; the salesperson is masked to OWN sales;
     * the admin sees all. Online roles never reach this component (policy
     * gate in mount).
     */
    protected function canSeeSale(SaleInvoice $invoice): bool
    {
        $user = auth()->user();

        if ($user?->hasRole('main_branch_admin')) {
            return true;
        }

        if ($user?->hasRole('branch_supervisor')) {
            return true; // the service is already branch-scoped
        }

        // Salesperson: own sales only (any date — ADR-018 transactional
        // search; see the class docblock's plan-vs-reality note).
        return (int) $invoice->salesperson_id === (int) $user?->id;
    }

    /** The service's standard not-found message (no existence leak). */
    protected function notFoundMessage(string $lookup): string
    {
        return __('No completed sale found for :lookup — nothing to return.', ['lookup' => $lookup]);
    }

    /** WF-10 step 1 — the sale lookup. */
    public function findSale(ReturnService $service): void
    {
        $this->resetSaleState();
        $this->lookupError = '';

        $branch = $this->branch();

        if (! $branch) {
            $this->lookupError = __('No branch assigned — returns are initiated at the original selling branch.');

            return;
        }

        $lookup = trim($this->lookup);

        if ($lookup === '') {
            $this->lookupError = __('Enter an invoice number, customer phone, or garment barcode.');

            return;
        }

        try {
            $invoice = $service->findOriginalSale($lookup, $branch);
        } catch (AmbiguousSaleLookupException $e) {
            // The candidate list — masked to the actor's scope before it is
            // displayed. A candidate hidden by the mask is INVISIBLE (the
            // mask removes it, it is not flagged).
            $masked = collect($e->candidates)->filter(fn (SaleInvoice $candidate) => $this->canSeeSale($candidate));

            if ($masked->count() === 1) {
                $this->loadSale($masked->first());

                return;
            }

            if ($masked->isEmpty()) {
                $this->lookupError = $this->notFoundMessage($lookup);

                return;
            }

            $this->candidates = $masked->map(fn (SaleInvoice $candidate) => $this->candidateSummary($candidate))->values()->all();

            $this->lookupError = __(':count completed sales match :lookup — select the invoice.', [
                'count' => count($this->candidates),
                'lookup' => $lookup,
            ]);

            return;
        } catch (OriginalSaleNotFoundException $e) {
            $this->lookupError = $e->getMessage();

            return;
        }

        // The actor mask — an own-scoped sale that is not the salesperson's
        // is INVISIBLE (the same message as a genuine not-found; no
        // existence leak).
        if (! $this->canSeeSale($invoice)) {
            $this->lookupError = $this->notFoundMessage($lookup);

            return;
        }

        $this->loadSale($invoice);
    }

    /** Select one ambiguous candidate by invoice id. */
    public function chooseCandidate(int $invoiceId, ReturnService $service): void
    {
        $candidate = collect($this->candidates)->firstWhere('id', $invoiceId);

        if ($candidate === null) {
            return;
        }

        $branch = $this->branch();

        if (! $branch) {
            $this->lookupError = __('No branch assigned — returns are initiated at the original selling branch.');

            return;
        }

        $invoice = $service->findOriginalSale($candidate['invoice_number'], $branch);

        $this->resetSaleState();

        if (! $this->canSeeSale($invoice)) {
            $this->lookupError = $this->notFoundMessage($candidate['invoice_number']);

            return;
        }

        $this->loadSale($invoice);
    }

    protected function resetSaleState(): void
    {
        $this->sale = null;
        $this->candidates = [];
        $this->selected = [];
        $this->defective = [];
        $this->reason = '';
        $this->initiateErrors = [];
    }

    /** @return array{id: int, invoice_number: string, completed_at: ?string, total_amount: float, customer: ?string} */
    protected function candidateSummary(SaleInvoice $candidate): array
    {
        return [
            'id' => $candidate->id,
            'invoice_number' => $candidate->invoice_number,
            'completed_at' => $candidate->completed_at?->format('Y-m-d H:i'),
            'total_amount' => (float) $candidate->total_amount,
            'customer' => $candidate->customer?->display_name ?? $candidate->customer?->phone,
        ];
    }

    protected function loadSale(SaleInvoice $invoice): void
    {
        $invoice->load(['items.product:id,code,name', 'items.productSize:id,size_label', 'items.garment:id,barcode,fiscal_year_serial,current_status', 'customer:id,phone,name']);

        $this->sale = $invoice;
        $this->selected = [];
        $this->defective = [];
    }

    /** WF-10 step 2 — initiate the pending return document. */
    public function initiate(ReturnService $service): void
    {
        $this->initiateErrors = [];

        if (! $this->sale) {
            $this->initiateErrors = ['lookup' => __('Find the original sale first.')];

            return;
        }

        $selectedIds = collect($this->selected)->filter()->keys()->values()->all();

        $dispositions = [];

        foreach ($selectedIds as $garmentId) {
            $dispositions[$garmentId] = ($this->defective[$garmentId] ?? false) ? 'damaged' : 'restock';
        }

        try {
            $return = $service->initiatePhysicalReturn(
                $this->sale,
                $selectedIds,
                $this->reason,
                auth()->user(),
                $dispositions,
            );
        } catch (AuthorizationException $e) {
            $this->initiateErrors = ['authorization' => $e->getMessage()];

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim (the 4.4 pattern).
            $this->initiateErrors = $e->errors();

            return;
        }

        $this->resetSaleState();
        $this->lookup = '';

        session()->flash('success', __('Return :number initiated (pending approval).', ['number' => $return->return_number]));

        $this->redirect(route('returns.show', $return), navigate: true);
    }

    public function render()
    {
        $this->authorize('initiatePhysical', SalesReturn::class);

        // The invoice's return state per line: which items are already
        // returned (the duplicate-prevention display — a returned line is
        // not selectable; the service remains the authority).
        $returnedLineIds = $this->sale
            ? ReturnItem::whereIn('sale_invoice_item_id', $this->sale->items->pluck('id'))->pluck('sale_invoice_item_id')->all()
            : [];

        return view('livewire.returns.initiate', [
            'returnedLineIds' => $returnedLineIds,
        ])->layout('layouts.app');
    }
}
