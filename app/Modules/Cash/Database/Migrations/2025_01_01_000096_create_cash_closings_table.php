<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create cash_closings — the WF-14 daily cash closing document (Session
 * 6.1 data model; the flow lands in 6.3 — docs/23 §Session 6.1
 * deliverable 1, docs/03 §3.10 EXACTLY).
 *
 * Columns are docs/03 §3.10 verbatim:
 *
 *  - opening_cash / expected_closing_cash / counted_cash — the closing's
 *    three money facts. expected is LEDGER-DERIVED (docs/23 §3.7 decision
 *    5, computed under the branch-account lock in 6.3); counted is the
 *    supervisor's physical count; neither is ever recomputed post-submit.
 *  - discrepancy — GENERATED ALWAYS AS (counted - expected) STORED: the
 *    supervisor records the FACTUAL count; the discrepancy is derived,
 *    never writable (WF-14's no-manual-discrepancy rule).
 *  - status CHECK ('submitted','investigating','resolved') with the
 *    docs/03 DEFAULT 'submitted' — investigation/resolution fields
 *    (investigated_by, resolution_notes, resolved_at) stay untouched
 *    until 6.4's resolution flow.
 *  - NO created_at/updated_at: docs/03 §3.10 defines submitted_at as the
 *    row's timestamp — the model runs $timestamps = false (the
 *    CashTransaction precedent).
 *
 * The duplicate backstop is DB-ENFORCED: UNIQUE(branch_id, closing_date)
 * — one closing per branch per day, structurally impossible to duplicate
 * (docs/23 §3.7 decision 5; the friendly same-day state guard in 6.3's
 * service sits IN FRONT of this backstop, the double-submit-safe pattern).
 *
 * NO useCurrent() (decision 16): submitted_at is stamped APP-SIDE by 6.3's
 * service — the docs/03 DEFAULT NOW() is superseded by the binding
 * app-side timestamp discipline (docs/23 §Session 6.1 deliverable 1,
 * final bullet).
 *
 * Index (docs/24 §5.1 binding plan): idx_cash_closings_status — the admin
 * resolution queue (status-filtered, submission-ordered).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_closings', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('branch_id');
            $table->date('closing_date');

            $table->decimal('opening_cash', 12, 2);
            $table->decimal('expected_closing_cash', 12, 2);
            $table->decimal('counted_cash', 12, 2);

            // docs/03 DEFAULT 'submitted'; CHECK below.
            $table->string('status', 20)->default('submitted');

            $table->unsignedBigInteger('submitted_by');

            // App-side stamp (decision 16 — no useCurrent()).
            $table->timestamp('submitted_at')->nullable();

            $table->unsignedBigInteger('investigated_by')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('submitted_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('investigated_by')->references('id')->on('users')->restrictOnDelete();

            // The duplicate backstop (docs/03 §3.10) — one closing per
            // branch per day, structurally impossible to duplicate.
            $table->unique(['branch_id', 'closing_date'], 'cash_closings_branch_date_unique');

            // docs/24 §5.1 — the admin resolution queue.
            $table->index(['status', 'submitted_at'], 'idx_cash_closings_status');
        });

        // The GENERATED discrepancy column (docs/03 §3.10).
        DB::statement(
            'ALTER TABLE cash_closings ADD COLUMN discrepancy NUMERIC(12,2) '
            .'GENERATED ALWAYS AS (counted_cash - expected_closing_cash) STORED'
        );

        DB::statement(
            'ALTER TABLE cash_closings ADD CONSTRAINT cash_closings_status_check '
            ."CHECK (status IN ('submitted','investigating','resolved'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_closings');
    }
};
