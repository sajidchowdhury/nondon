<?php

namespace App\Modules\Sales\Exceptions;

use App\Modules\Inventory\Models\Garment;
use RuntimeException;

/**
 * Thrown by SaleService::complete() when a garment in the cart cannot be
 * sold — either because it is not in a saleable status (available/clearance),
 * or because it is not at the salesperson's branch, or because another
 * concurrent cashier locked and sold it first (the FOR UPDATE row-level lock
 * re-check inside the transaction catches this).
 *
 * Session 7.2 (docs/25 §3.7 decision 16): the DEFAULT message names a
 * frozen garment as "frozen for stock count" (WF-18 step 4's "blocked with
 * message") — the exception carries the status, and every catch site that
 * shows the message (the POS checkout) names the freeze.
 *
 * Error shape (per doc 07 §6):
 *   code:    garment_not_available
 *   payload: garment_id, current_status
 */
class GarmentNotAvailableException extends RuntimeException
{
    public function __construct(
        public readonly int $garmentId,
        public readonly ?string $currentStatus = null,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : ($currentStatus === Garment::STATUS_FROZEN
                    ? __('Garment :id is frozen for stock count — the sale is blocked until the count is released.', ['id' => $garmentId])
                    : __('Garment :id is no longer available for sale.', ['id' => $garmentId]))
        );
    }

    public function toPayload(): array
    {
        return [
            'code' => 'garment_not_available',
            'garment_id' => $this->garmentId,
            'current_status' => $this->currentStatus,
        ];
    }
}
