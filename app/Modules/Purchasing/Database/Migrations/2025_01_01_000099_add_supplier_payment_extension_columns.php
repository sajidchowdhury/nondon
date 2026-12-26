<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier-payment extension columns — the WF-23 flow's three documented
 * additions to the docs/03 §3.15 document (Session 6.6; docs/23 §Session 6.6
 * deliverable 2 — docs/03-compatible extension columns, the Phase 5
 * `refund_reference` / `advance_payment_reference` precedent: a column the
 * workflow needs that docs/03 does not define, added with its semantics
 * recorded here rather than as a speculative table).
 *
 *  - needs_review — the duplicate-DETECTION flag (WF-23 step 8): set at
 *    record time when a CONFIRMED payment with the same (supplier, amount,
 *    payment_date) already exists. FLAGS, never blocks — two legitimate
 *    same-day installments must work (decision 10). The admin sees the
 *    flag on the confirm queue (6.8).
 *  - reversal_reason — the WF-23 step 9 correction's mandatory reason: the
 *    original payment row's status flips to `reversed` and carries the
 *    reason; the money correction itself is the append-only ledger
 *    counter-row (never an edit of the original amount).
 *  - damage_report_id — the credit-note linkage (decision 11): a NEGATIVE
 *    payment settles a supplier return — the damaged goods the supplier
 *    took back — and names the report it settles (nullable: a generic
 *    goodwill credit has none). RESTRICT on delete: a report that settled
 *    a credit note is evidence, never erasable.
 *
 * No useCurrent() (decision 16) — no timestamps are added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->boolean('needs_review')->default(false);
            $table->text('reversal_reason')->nullable();
            $table->unsignedBigInteger('damage_report_id')->nullable();

            $table->foreign('damage_report_id')->references('id')->on('damage_reports')->restrictOnDelete();

            // The confirm queue's flagged rows (6.8) — the draft/flag filter.
            $table->index(['status', 'needs_review'], 'idx_supplier_payments_review');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropForeign(['damage_report_id']);
            $table->dropIndex('idx_supplier_payments_review');
            $table->dropColumn(['needs_review', 'reversal_reason', 'damage_report_id']);
        });
    }
};
