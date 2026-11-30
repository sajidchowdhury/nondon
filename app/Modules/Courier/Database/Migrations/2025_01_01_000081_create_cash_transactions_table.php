<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the MINIMAL cash_transactions footprint required by WF-16
 * (Session 4.8, docs/17 §3.6 decision 5 — the Phase 6 hand-off boundary).
 *
 * Append-only ledger of cash movements. Phase 4's ONLY writer is the
 * courier settlement: ONE 'courier_settlement' credit row per confirmed
 * settlement (the ledger row and the account-balance update share one
 * transaction and one row lock — they cannot drift). The Phase 6 boundary
 * is asserted by test: after settlement flows, NO transaction row of any
 * other type exists (CourierSettlementTest — the cash hand-off guard).
 *
 * The transaction_type CHECK carries the full docs/03 §3.13 enum (the
 * documented type vocabulary — known design, not speculative columns) so
 * Phase 6 never alters a CHECK to add its types; Phase 4's writers simply
 * never produce them. Columns are exactly docs/03 §3.13 — WF-16 needs
 * every one of them (amount signed: positive credit, negative debit;
 * balance_after the account mirror; reference_* the polymorphic link to
 * the settlement; performed_by explicit actor attribution).
 *
 * @deferred(Phase 6) handovers / closings / expenses / supplier payments /
 * bank deposits write through their own Phase 6 services — this table is
 * their ledger, not their workflow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cash_account_id');
            $table->string('transaction_type', 30);
            $table->decimal('amount', 12, 2); // positive = credit, negative = debit
            $table->decimal('balance_after', 12, 2);

            $table->string('reference_type', 30)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();

            $table->unsignedBigInteger('performed_by');
            $table->timestamp('performed_at');
            $table->text('notes')->nullable();

            $table->foreign('cash_account_id')->references('id')->on('cash_accounts')->restrictOnDelete();
            $table->foreign('performed_by')->references('id')->on('users')->restrictOnDelete();

            // docs/03 §3.13 idx_cash_tx_account — the account ledger view
            // (most recent first).
            $table->index(['cash_account_id', 'performed_at'], 'idx_cash_tx_account');
        });

        DB::statement(
            'ALTER TABLE cash_transactions ADD CONSTRAINT cash_transactions_type_check '
            ."CHECK (transaction_type IN ('sale_collection','refund_disbursement','handover_out',"
            ."'handover_in','expense','bank_deposit','adjustment','opening_balance',"
            ."'courier_settlement','supplier_payment','advance_receipt'))"
        );

        DB::statement(
            'ALTER TABLE cash_transactions ADD CONSTRAINT cash_transactions_amount_check '
            .'CHECK (amount <> 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transactions');
    }
};
