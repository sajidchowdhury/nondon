<?php

namespace App\Modules\Returns\Exceptions;

use RuntimeException;

/**
 * Thrown by ReturnService::findOriginalSale() when a lookup (invoice
 * number / customer phone / garment barcode) finds NO completed,
 * returnable sale (WF-10 step 1c — "System finds original sale_invoices
 * record"). TYPED, per docs/19 §Session 5.4 deliverable 3 — the UI (5.5)
 * renders lookup failures from the type, not from string matching.
 *
 * Covers every not-found shape with a NAMED, actionable message:
 *   - no invoice with that number,
 *   - an invoice with that number exists but is draft/voided (not a
 *     completed sale — nothing to return against),
 *   - no completed sale for that customer phone (after normalization and
 *     merged-duplicate resolution),
 *   - no un-returned completed sale line for that garment barcode.
 *
 * Cross-branch sales are ALSO "not found" from the looking branch — the
 * lookup is branch-scoped (BRD §11.1: cross-branch returns do not exist,
 * so a cross-branch sale must be invisible to the lookup, not merely
 * rejected later; the 5.5 lookup test pins the invisibility).
 *
 * Error shape (the GarmentNotAvailableException convention):
 *   code:    original_sale_not_found
 *   payload: lookup (the raw term), lookup_type
 */
class OriginalSaleNotFoundException extends RuntimeException
{
    public function __construct(
        public readonly string $lookup,
        public readonly string $lookupType,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : __('No completed sale found for :lookup — nothing to return.', ['lookup' => $lookup])
        );
    }

    public function toPayload(): array
    {
        return [
            'code' => 'original_sale_not_found',
            'lookup' => $this->lookup,
            'lookup_type' => $this->lookupType,
        ];
    }
}
