<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Session 4.7 — the DB-level backstops for idempotent advance recording
 * (docs/17 §4.7 deliverable 1; docs/18 §3.1 item 3; docs/16 §R5 item 3).
 *
 * The application state guard (OnlinePaymentService::recordAdvance) is
 * necessary but NOT sufficient: docs/16 §R5 item 3 explicitly requires
 * more than application logic ("unique constraint or idempotency key on
 * the callback reference — application logic alone is not acceptable").
 * Two PostgreSQL guards are added to the online_orders table:
 *
 * 1. `online_orders_advance_payment_check` (CHECK constraint) — the
 *    evidence-completeness invariant of the payment status machine:
 *      - `advance_received` is only committable on an ADVANCE order WITH
 *        the complete evidence triple (method + reference + timestamp).
 *        A half-written "payment" — status flipped without its evidence —
 *        is structurally uncommittable, no matter which code path tries.
 *      - a COD order can never carry advance evidence (the advance
 *        evidence columns are the advance path's exclusive record —
 *        phase-5 refund states RETAIN the evidence as the historical
 *        payment record, so the constraint is deliberately one-directional
 *        and never demands `advance_received` when evidence exists).
 *      - `cod_pending` / `cod_settled` are only committable on COD orders.
 *
 * 2. `online_orders_advance_reference_unique` (PARTIAL UNIQUE INDEX) —
 *    the reference IS the idempotency key: one money movement (identified
 *    by its method + staff-entered reference, e.g. the bKash/Nagad TrxID)
 *    can be recorded EXACTLY ONCE across the whole table. The same-order
 *    replay is caught first by the row-locked state guard (and the index
 *    is its backstop); a reference re-entered on a DIFFERENT order — the
 *    realistic double-application error the application guard cannot see
 *    — is rejected by the index alone. The future gateway webhook
 *    (docs/17 Appendix B-4) inherits this exact guarantee for gateway
 *    transaction references.
 *
 * Rule-2 amendment note (docs/17 §4.7): the plan's phrase "a partial
 * unique index on the order (one advance record per order)" assumed a
 * separate payments table; the implemented schema (docs/03 §3.8 — the
 * evidence lives on the order row itself) makes one-record-per-order
 * structural, so the binding requirement from docs/16 §R5 item 3 is
 * delivered as (a) the evidence-completeness CHECK and (b) the reference
 * uniqueness index above. Both documented in docs/17 §4.7 in the same
 * commit (rule 2: fix the plan, never silently improvise).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE online_orders ADD CONSTRAINT online_orders_advance_payment_check CHECK ('
            // advance_received ⇒ advance order + complete evidence triple.
            ." (payment_status <> 'advance_received' OR ("
            ." payment_method = 'advance'"
            .' AND advance_payment_method IS NOT NULL'
            .' AND advance_payment_reference IS NOT NULL'
            .' AND advance_received_at IS NOT NULL))'
            // A COD order never carries advance evidence.
            ." AND (payment_method <> 'cod' OR ("
            .' advance_payment_method IS NULL'
            .' AND advance_payment_reference IS NULL'
            .' AND advance_received_at IS NULL))'
            // cod_pending / cod_settled are COD-only states.
            ." AND (payment_status NOT IN ('cod_pending','cod_settled')"
            ." OR payment_method = 'cod'))"
        );

        DB::statement(
            'CREATE UNIQUE INDEX online_orders_advance_reference_unique'
            .' ON online_orders (advance_payment_method, advance_payment_reference)'
            .' WHERE advance_payment_reference IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS online_orders_advance_reference_unique');
        DB::statement('ALTER TABLE online_orders DROP CONSTRAINT IF EXISTS online_orders_advance_payment_check');
    }
};
