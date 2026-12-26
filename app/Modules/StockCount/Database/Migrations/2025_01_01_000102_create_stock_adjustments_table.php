<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the stock_adjustments table (Session 7.1 — docs/25 §Session 7.1
 * deliverable 1; docs/03 §3.12 EXACTLY plus THE DOCUMENTED AMENDMENT —
 * decision 5).
 *
 * THE AMENDMENT (docs/03 §3.12 amended in the same commit): docs/03's
 * `approved_by BIGINT NOT NULL` cannot represent a PROPOSED adjustment.
 * Adjustments are PROPOSED then DECIDED (docs/25 §3.7 decision 5): the
 * recovery report (WF-20 step 3d) and the misplaced report (WF-21 step 3a)
 * are `restore` / `location_change` rows that exist BEFORE the Main Branch
 * Admin decides them — a pending row has submitted_by but no approver yet.
 * Hence `approved_by` is NULLABLE here, and the decision surface is made
 * explicit with the extension columns:
 *
 *   - status              pending|approved|rejected (CHECK below)
 *   - submitted_at        when the report/decision proposal was made
 *   - rejected_by/at,
 *     rejection_reason    the admin's named refusal (the garment stays
 *                         untouched — WF-19)
 *   - stock_count_line_id the exact discrepancy line a count-driven
 *                         adjustment decides (nullable — out-of-count
 *                         reports have none); UNIQUE WHERE NOT NULL — a
 *                         line is decided EXACTLY once (docs/26 §5.1)
 *   - evidence_path       the recovery/misplaced photo reference
 *   - missing_movement_id the original missing_report movement a `restore`
 *                         adjustment recovers FROM (nullable FK →
 *                         inventory_movements, RESTRICT — the ledger is
 *                         append-only and the recovery references it
 *                         forever, decision 6; never erased)
 *   - from/to_location_id the location half of a location_change
 *                         (docs/03 has the branch halves only)
 *
 * docs/03's `approved_at TIMESTAMPTZ DEFAULT NOW()` default is NOT applied
 * (decision 16 — every timestamp app-side now()); approved_at is nullable
 * for the same reason approved_by is.
 *
 * created_at only (docs/03); timestamps app-side (decision 13). FKs
 * RESTRICT — adjustments are audit-bearing history.
 *
 * NO business flow writes this table in Session 7.1 — the recovery /
 * misplaced reports are 7.5/7.6, the admin's per-line decisions are 7.4
 * (StockAdjustmentService); the movement writers behind decision 4 are the
 * registry entries THIS session installs (ALLOWED_FROM_STATUSES).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_count_id')->nullable();
            $table->unsignedBigInteger('garment_id');
            $table->string('adjustment_type', 30); // CHECK below

            // The proposed correction (status_change / location_change /
            // write_off / restore — docs/25 §3.7 decision 4's mapping).
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->unsignedBigInteger('from_branch_id')->nullable();
            $table->unsignedBigInteger('to_branch_id')->nullable();
            $table->unsignedBigInteger('from_location_id')->nullable(); // documented extension
            $table->unsignedBigInteger('to_location_id')->nullable();   // documented extension

            $table->string('reason', 255); // NOT NULL — every adjustment is reasoned (WF-19)
            $table->unsignedBigInteger('submitted_by')->nullable();

            // THE AMENDMENT — nullable (docblock above; decision 5).
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable(); // no DEFAULT NOW() (decision 16)

            // Documented extension columns (docblock above — decision 5).
            $table->string('status', 20)->default('pending'); // CHECK below
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->unsignedBigInteger('stock_count_line_id')->nullable();
            $table->text('evidence_path')->nullable();
            $table->unsignedBigInteger('missing_movement_id')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->foreign('stock_count_id')->references('id')->on('stock_counts')->restrictOnDelete();
            $table->foreign('garment_id')->references('id')->on('garments')->restrictOnDelete();
            $table->foreign('from_branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('to_branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('from_location_id')->references('id')->on('stock_locations')->restrictOnDelete();
            $table->foreign('to_location_id')->references('id')->on('stock_locations')->restrictOnDelete();
            $table->foreign('submitted_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('rejected_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('stock_count_line_id')->references('id')->on('stock_count_lines')->restrictOnDelete();
            $table->foreign('missing_movement_id')->references('id')->on('inventory_movements')->restrictOnDelete();

            // docs/26 §5.1 binding index plan:
            // - the pending-adjustment queue
            $table->index(['status', 'submitted_at'], 'idx_stock_adjustments_status');
            // - a garment's adjustment history
            $table->index('garment_id', 'idx_stock_adjustments_garment');
        });

        DB::statement(
            'ALTER TABLE stock_adjustments ADD CONSTRAINT stock_adjustments_type_check '
            ."CHECK (adjustment_type IN ('status_change','location_change','write_off','restore'))"
        );

        DB::statement(
            'ALTER TABLE stock_adjustments ADD CONSTRAINT stock_adjustments_status_check '
            ."CHECK (status IN ('pending','approved','rejected'))"
        );

        // docs/26 §5.1 — a count line is decided EXACTLY once (partial
        // UNIQUE; out-of-count rows keep stock_count_line_id NULL and are
        // exempt — PG UNIQUE ignores NULLs).
        DB::statement(
            'CREATE UNIQUE INDEX uq_stock_adjustments_line_decided '
            .'ON stock_adjustments (stock_count_line_id) WHERE stock_count_line_id IS NOT NULL'
        );

        // docs/26 §5.1 — ONE pending out-of-count report per garment
        // (recovery / misplaced — 7.5/7.6): a garment with an undecided
        // report cannot accumulate a second one. In-count rows (the admin's
        // per-line decisions) are exempt on both conditions.
        DB::statement(
            'CREATE UNIQUE INDEX uq_stock_adjustments_one_pending_report '
            ."ON stock_adjustments (garment_id) WHERE status = 'pending' AND stock_count_id IS NULL"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
    }
};
