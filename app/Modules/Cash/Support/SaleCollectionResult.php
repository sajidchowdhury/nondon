<?php

namespace App\Modules\Cash\Support;

use App\Modules\Cash\Models\CashTransaction;

/**
 * SaleCollectionResult — what ONE SaleCompleted handling did with the
 * sale's cash (Session 6.3, docs/23 §Session 6.3 deliverable 1).
 *
 * The listener never throws for a ledger REFUSAL and never throws for a
 * no-op — the SALE already committed and the POS flow must finish to the
 * receipt (docs/23 §3.7 decision 4: "the sale is immutable and never rolls
 * back for a cash-posting failure"). The outcome is REPORTED through this
 * value object instead:
 *
 *  - POSTED            — cash legs posted (rows carry the exact ledger rows).
 *  - ALREADY_RECORDED  — the re-record guard found this invoice's collection
 *                        rows under the invoice lock: nothing re-posted
 *                        (idempotent per invoice — the double-dispatch case).
 *  - NO_CASH           — the sale carried no cash-method payment rows: zero
 *                        rows, no account provisioned (a touch that posts
 *                        nothing is not a touch — decision 8).
 *  - REFUSED           — CashLedgerService refused the posting (the named
 *                        failure mode: an INACTIVE salesperson account, or
 *                        any other typed ledger refusal). Zero rows, the
 *                        refusal NAMED in $reason and logged — never a
 *                        silent skip. The missing cash row is what the
 *                        account-ledger reconciliation / the handover balance
 *                        will surface; a manual re-trigger of the event after
 *                        the admin reactivates the account posts it.
 *  - SKIPPED           — an offline-synced invoice (@deferred(Phase 8): the
 *                        offline sync engine owns when offline cash is
 *                        recognized) — zero rows.
 */
final class SaleCollectionResult
{
    public const POSTED = 'posted';

    public const ALREADY_RECORDED = 'already_recorded';

    public const NO_CASH = 'no_cash';

    public const REFUSED = 'refused';

    public const SKIPPED = 'skipped';

    /**
     * @param  array<int, CashTransaction>  $rows  the posted ledger rows (POSTED only)
     * @param  int  $cashLegCount  the cash-method payment rows the sale carried
     * @param  string|null  $reason  the named refusal / skip reason (REFUSED / SKIPPED)
     */
    public function __construct(
        public readonly string $status,
        public readonly array $rows = [],
        public readonly int $cashLegCount = 0,
        public readonly ?string $reason = null,
    ) {}

    public function wasPosted(): bool
    {
        return $this->status === self::POSTED;
    }

    /** The total cash credited by this handling (0 for every non-posted outcome). */
    public function postedTotal(): float
    {
        return round((float) collect($this->rows)->sum(fn ($row) => (float) $row->amount), 2);
    }
}
