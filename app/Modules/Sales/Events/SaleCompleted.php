<?php

namespace App\Modules\Sales\Events;

use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by SaleService::complete() AFTER the POS sale's transaction
 * commits (ADR-021 — Session 6.3 moved the dispatch out of the sale
 * transaction: a listener can never roll a committed sale back, and its
 * own writes never ride inside the sale's).
 *
 * Downstream listeners:
 *  - Inventory: already updated inside the transaction via
 *    InventoryMovementService::record(TYPE_SALE) — no listener needed.
 *  - Audit: the per-document 'sale.complete' AuditableEvent is dispatched
 *    inside the transaction; this SaleCompleted event is the domain event
 *    for cross-module listeners.
 *  - Cash (Session 6.3 — the anchor this docblock carried since Phase 3):
 *    App\Modules\Cash\Listeners\SaleCollectionListener posts one
 *    `sale_collection` credit per cash-method `sale_payments` row to the
 *    completing user's salesperson account, in its OWN transaction,
 *    idempotent per invoice (docs/23 §3.7 decisions 1 + 4, ADR-027).
 *  - Phase 9 (Reporting): will add a listener that updates the
 *    daily_sales_summary projection.
 *
 * Listener registration lives in CashServiceProvider::boot() (the module
 * provider convention — no changes to SaleService were needed to subscribe).
 */
class SaleCompleted
{
    use Dispatchable;

    public function __construct(
        public readonly SaleInvoice $invoice
    ) {}
}
