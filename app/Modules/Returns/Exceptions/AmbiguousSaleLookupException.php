<?php

namespace App\Modules\Returns\Exceptions;

use App\Modules\Sales\Models\SaleInvoice;
use RuntimeException;

/**
 * Thrown by ReturnService::findOriginalSale() when a lookup matches MORE
 * THAN ONE completed sale and the service cannot pick one (WF-10 step 1 —
 * the typed "ambiguous" failure named by docs/19 §Session 5.4
 * deliverable 3). The customer-phone lookup is the realistic trigger — a
 * customer with several completed invoices — and the UI (5.5) renders the
 * candidate list from `candidates` ("candidate sale display" deliverable,
 * masked to authorization scope there).
 *
 * Candidates are lightweight sale summaries (id, invoice_number,
 * completed_at, total_amount) — NEVER purchase-cost or supplier data (the
 * StockQueryService discipline; the Returns module never reads them).
 *
 * Error shape (the GarmentNotAvailableException convention):
 *   code:    original_sale_ambiguous
 *   payload: lookup, lookup_type, candidates[]
 */
class AmbiguousSaleLookupException extends RuntimeException
{
    /**
     * @param  array<int, SaleInvoice>  $candidates  The matching completed
     *                                               sales, most recent first.
     */
    public function __construct(
        public readonly string $lookup,
        public readonly string $lookupType,
        public readonly array $candidates,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : __(':count completed sales match :lookup — specify the invoice number.', [
                    'count' => count($candidates),
                    'lookup' => $lookup,
                ])
        );
    }

    /** Lightweight candidate summaries for the UI (no cost/supplier data). */
    public function toPayload(): array
    {
        return [
            'code' => 'original_sale_ambiguous',
            'lookup' => $this->lookup,
            'lookup_type' => $this->lookupType,
            'candidates' => collect($this->candidates)->map(fn (SaleInvoice $invoice) => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'completed_at' => optional($invoice->completed_at)->toIso8601String(),
                'total_amount' => (float) $invoice->total_amount,
            ])->all(),
        ];
    }
}
