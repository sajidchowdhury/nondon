<?php

namespace App\Modules\Inventory\Support;

use App\Modules\Inventory\Models\Garment;

/**
 * The WF-18 "frozen for stock count" refusal copy — named on EVERY path
 * that refuses a non-sellable garment (docs/25 §3.7 decision 16).
 *
 * The POS has carried the copy since Phase 3 (PointOfSale::rejectionReason).
 * Session 7.2 adds it to the transfer-request, transfer-dispatch,
 * online-confirmation, online-dispatch and return paths: wherever a service
 * refuses a garment on its status, it asks this helper FIRST — a frozen
 * garment gets the named copy (the customer-facing requirement "blocked
 * with message" — WF-18 step 4), any other status keeps the path's own
 * message. The helper returns null for a null garment (the caller's
 * "no longer exists" copy applies) and for every non-frozen status.
 */
final class FrozenGarmentRefusal
{
    /**
     * The named copy for a frozen garment, or null when the caller's own
     * path-specific message should apply.
     *
     * @param  string  $action  the path's action, as a noun phrase ("a transfer request")
     */
    public static function copy(?Garment $garment, string $action): ?string
    {
        if ($garment === null || $garment->current_status !== Garment::STATUS_FROZEN) {
            return null;
        }

        return __('Garment :barcode is frozen for stock count — :action is blocked until the count is released.', [
            'barcode' => $garment->barcode,
            'action' => $action,
        ]);
    }
}
