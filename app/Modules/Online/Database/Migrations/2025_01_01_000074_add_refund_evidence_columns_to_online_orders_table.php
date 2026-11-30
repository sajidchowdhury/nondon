<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session 5.6 — the DB-level evidence + idempotency backstops for online
 * order refunds (docs/19 §Session 5.6 deliverable 1; docs/16 §R5 item 3's
 * refund-side application).
 *
 * The payment-status exits `refunded` / `partially_refunded` were
 * pre-declared by docs/03 §3.8 (CHECK vocabulary) and Phase 4's models;
 * they become writable through OnlinePaymentService::recordRefund() in
 * this session. As with the advance path (migration 000073), the evidence
 * lives ON the order row (docs/03 §3.8's modeling — no separate payments
 * table) and the reference IS the idempotency key:
 *
 * Columns (all nullable — an order carries refund evidence only after a
 * refund actually moved; created once, used here, the Phase 4
 * forward-column precedent):
 *
 *  - refund_method    VARCHAR(30)  — the refund rail (payment_methods
 *                                    name vocabulary — cash/bkash/nagad/
 *                                    bank_transfer/card; the same rail
 *                                    vocabulary returns.refund_method
 *                                    carries for physical refunds).
 *  - refund_reference VARCHAR(100) — the staff-entered money-movement
 *                                    reference (bKash/Nagad TrxID, bank
 *                                    slip). STAFF-ENTERED, not gateway-
 *                                    sensitive material (the advance
 *                                    column's documented stance).
 *  - refund_amount    NUMERIC(12,2) — the CUMULATIVE refunded amount
 *                                    (sum of the order's refunded item
 *                                    final_prices — server-derived, never
 *                                    client-supplied, the 4.8 rule).
 *                                    Subsequent partial refunds update it.
 *  - refunded_at      TIMESTAMPTZ  — the latest refund's timestamp (the
 *                                    evidence columns as a whole carry
 *                                    the LATEST refund's rail facts; the
 *                                    append-only per-refund history lives
 *                                    in `returns` + `cash_transactions` +
 *                                    the audit trail — the order row is
 *                                    the fast-read payment surface, the
 *                                    same split the advance columns use).
 *
 * 1. `online_orders_refund_evidence_check` (CHECK constraint) — the
 *    evidence-completeness invariant, mirrored from the advance path with
 *    ONE deliberate difference: a refund transition requires the rail +
 *    timestamp (refund_method + refunded_at), but NOT the reference —
 *    CASH refunds legitimately carry none (the WF-10 step 5c stance: "if
 *    digital: record reference"; cash records custody in the ledger, the
 *    digital rails' reference is mandatory at the SERVICE level via
 *    payment_methods.requires_reference). A half-written refund (status
 *    flipped without its rail + timestamp) is structurally uncommittable.
 *    (refund_amount is not in the CHECK on purpose: the authority
 *    derives it server-side and a zero-amount refund never reaches the
 *    payment transition at all.)
 *
 * 2. `online_orders_refund_reference_unique` (PARTIAL UNIQUE INDEX on
 *    (refund_method, refund_reference) WHERE refund_reference IS NOT
 *    NULL) — one money movement (identified by its rail + staff-entered
 *    reference) can be recorded as a refund EXACTLY ONCE across the whole
 *    table. The same-order replay is caught by the row-locked state guard
 *    first; the cross-order double-application — the realistic error the
 *    per-order guard cannot see — by this index. The advance index
 *    (000073) covers the inbound direction; this index covers the
 *    outbound direction of the same money-movement identity.
 *
 * Rule-2 note: the session plan's phrase "partial-unique backstop on
 * (refund_method, refund_reference) for online refunds" is delivered
 * exactly as planned; the per-order evidence columns make one-refund-
 * record-per-order structural (the latest refund's facts), which the
 * docblock of OnlinePaymentService::recordRefund documents.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('refund_method', 30)->nullable()->after('advance_received_at');
            $table->string('refund_reference', 100)->nullable()->after('refund_method');
            $table->decimal('refund_amount', 12, 2)->nullable()->after('refund_reference');
            $table->timestamp('refunded_at')->nullable()->after('refund_amount');
        });

        DB::statement(
            'ALTER TABLE online_orders ADD CONSTRAINT online_orders_refund_evidence_check CHECK ('
            ." (payment_status NOT IN ('refunded','partially_refunded') OR ("
            .' refund_method IS NOT NULL'
            .' AND refunded_at IS NOT NULL)))'
        );

        DB::statement(
            'CREATE UNIQUE INDEX online_orders_refund_reference_unique'
            .' ON online_orders (refund_method, refund_reference)'
            .' WHERE refund_reference IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS online_orders_refund_reference_unique');
        DB::statement('ALTER TABLE online_orders DROP CONSTRAINT IF EXISTS online_orders_refund_evidence_check');

        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn(['refund_method', 'refund_reference', 'refund_amount', 'refunded_at']);
        });
    }
};
