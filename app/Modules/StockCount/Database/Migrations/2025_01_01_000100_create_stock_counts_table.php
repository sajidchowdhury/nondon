<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the stock_counts table (Session 7.1 — docs/25 §Session 7.1
 * deliverable 1; docs/03 §3.12 EXACTLY, plus the documented extension
 * columns — decision 5, the Phase 6 extension-column precedent).
 *
 * The count document is a STATUS MACHINE, not a balance writer: WF-17's
 * post-condition holds — initiating, counting and completing a count write
 * zero balance changes (docs/25 §3.7 decision 3). The completion counters
 * (expected_count / physical_count / discrepancy_count) are derived facts
 * written by 7.3's completion from the lines — deliberately NOT a GENERATED
 * column (the derivation needs the line semantics: was_found, the
 * discrepancy vocabulary, the unexpected-line rule; a stored expression
 * would freeze those semantics into the schema — docs/25 deliverable 1
 * records the choice).
 *
 * Documented extension columns (docs/25 §3.4, amended into docs/03 §3.12
 * in the same commit — decision 5): rejected_by / rejected_at /
 * rejection_reason — a whole-count rejection (WF-17 step 6) or the
 * initiator's cancellation ("cancelled" is `rejected` with the mandatory
 * reason; the status vocabulary stays exactly docs/03's six words).
 *
 * EVERY timestamp is app-side now() — NO useCurrent()/DB defaults anywhere
 * (decision 13; the Phase 6 decision-16 discipline carried forward). All
 * FKs are RESTRICT: a count document is audit-bearing history — branches,
 * users and garments referenced by a landed count are never hard-deleted.
 *
 * NO business flow writes this table in Session 7.1 — data model only;
 * StockCountService::initiate() is Session 7.2.
 *
 * Indexes are the docs/26 §5.1 BINDING index plan for the phase.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            // CNT-{YY}-{NNNNN} — StockCountNumberService (7.1, advisory
            // offset 9000009); the UNIQUE backstop makes a duplicate number
            // structurally impossible even under a service bug.
            $table->string('count_number', 50)->unique();
            $table->unsignedBigInteger('branch_id');
            $table->string('scope_type', 20); // CHECK full|selective below
            $table->jsonb('scope_filter')->nullable(); // {products:[],sizes:[],garment_ids:[]}
            $table->string('freeze_type', 20); // CHECK none|full_branch|selective below
            $table->timestamp('freeze_started_at')->nullable();
            $table->timestamp('freeze_released_at')->nullable();

            // Derived by completion (7.3) from the lines — see docblock.
            $table->unsignedInteger('expected_count')->nullable();
            $table->unsignedInteger('physical_count')->nullable();
            $table->unsignedInteger('discrepancy_count')->nullable();

            $table->string('status', 20); // CHECK planned|in_progress|counted|submitted|approved|rejected below

            $table->unsignedBigInteger('initiated_by')->nullable();
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();

            // Documented extensions (docblock above — decision 5).
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();

            // created_at only — docs/03 has no updated_at on the document;
            // stamped app-side (decision 13).
            $table->timestamp('created_at')->nullable();

            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('initiated_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('counted_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('rejected_by')->references('id')->on('users')->restrictOnDelete();

            // docs/26 §5.1 binding index plan:
            // - the open-count guard (7.2: one OPEN count per branch) + the
            //   branch's count list
            $table->index(['branch_id', 'status'], 'idx_stock_counts_branch_status');
            // - the admin approval queue (7.8)
            $table->index(['status', 'submitted_at'], 'idx_stock_counts_status_submitted');
        });

        DB::statement(
            'ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_scope_type_check '
            ."CHECK (scope_type IN ('full','selective'))"
        );

        DB::statement(
            'ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_freeze_type_check '
            ."CHECK (freeze_type IN ('none','full_branch','selective'))"
        );

        DB::statement(
            'ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_status_check '
            ."CHECK (status IN ('planned','in_progress','counted','submitted','approved','rejected'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_counts');
    }
};
