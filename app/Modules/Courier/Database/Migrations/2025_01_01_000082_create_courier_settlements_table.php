<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the courier_settlements table (WF-16 — Session 4.8, docs/03 §3.11).
 *
 * One row per courier settlement statement reconciled by an online
 * supervisor: the header carries the statement's money totals and the
 * credited net amount. Header totals are RECOMPUTED from the settlement
 * lines server-side (docs/17 §4.8 deliverable 2 — client-supplied totals
 * are never trusted); net_amount_received is validated against the sum of
 * the line nets (the statement net must reconcile with its own lines).
 *
 * status (docs/03 §3.11): 'reconciled' on the confirming transaction —
 * 'disputed' / 'adjusted' are the later investigation outcomes (admin
 * end-of-day review is Phase 9 reporting — @deferred(Phase 9); a settlement
 * is never edited in Phase 4, so no path sets them yet).
 *
 * There is NO draft state: the settlement header + lines are persisted in
 * the ONE confirm transaction (createSettlement() is a pure read-only
 * classification — the write happens exactly once, in confirmSettlement()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('settlement_number', 50)->unique(); // CS-25-00001

            $table->unsignedBigInteger('online_channel_account_id');
            $table->date('settlement_date');

            $table->decimal('total_cod_collected', 12, 2);
            $table->decimal('total_courier_charges', 12, 2)->default(0);
            $table->decimal('total_cod_fees', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('net_amount_received', 12, 2);

            $table->unsignedBigInteger('reconciled_by');
            $table->timestamp('reconciled_at');
            $table->string('status', 20)->default('reconciled');
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->foreign('online_channel_account_id')->references('id')->on('cash_accounts')->restrictOnDelete();
            $table->foreign('reconciled_by')->references('id')->on('users')->restrictOnDelete();

            // Non-admin settlement lists are pinned to today (ADR-018) and
            // the list orders by date — the header's query index.
            $table->index('settlement_date', 'idx_courier_settlements_date');
        });

        DB::statement(
            'ALTER TABLE courier_settlements ADD CONSTRAINT courier_settlements_status_check '
            ."CHECK (status IN ('reconciled','disputed','adjusted'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_settlements');
    }
};
