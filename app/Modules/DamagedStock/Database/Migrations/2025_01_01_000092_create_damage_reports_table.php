<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the damage_reports table (Session 5.1 — docs/19 §Session 5.1
 * deliverable 1).
 *
 * Exact columns per docs/03 §3.13. The report row IS the routing document
 * for WF-12 (docs/19 §3.7 decision 8, docs/20 §4.2 crux B): the damage
 * report row itself carries the supervisor's signed hand-off
 * (verified_by/verified_at) and the admin disposition decision
 * (disposition/disposition_by/disposition_at/disposition_notes) — NO
 * transfer request is created for damaged-garment routing, and there is
 * NO supplier_returns table (docs/19 §3.7 decision 9, docs/20 §4.4
 * crux D — the row is the supplier-return record too, with
 * disposition = return_to_supplier | rejected_by_supplier).
 *
 * Timestamps: docs/03 §3.13 defines reported_at ONLY — no created_at /
 * updated_at columns; the model sets $timestamps = false. The disposition
 * enum carries all EIGHT documented values from day one (the vocabulary
 * is the WF-12 state machine; Sessions 5.2/5.3 write them, this migration
 * never alters a CHECK later — the Phase 4 rule).
 *
 * Indexes: the docs/20 §5.1 binding plan — garment trail, inspection
 * board / disposition console (branch + status), list default ordering,
 * disposition filter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('damage_reports', function (Blueprint $table) {
            $table->id();
            $table->string('report_number', 50)->unique();
            $table->unsignedBigInteger('garment_id');
            $table->unsignedBigInteger('branch_id'); // reporting branch
            $table->unsignedBigInteger('reported_by');
            $table->timestamp('reported_at')->useCurrent();

            $table->text('damage_description'); // NOT NULL
            $table->text('evidence_path')->nullable();

            // Supervisor verification (WF-12 step 2 — the signed hand-off).
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();

            // Admin disposition (WF-12 steps 4-6). The CHECK carries the
            // full eight-value vocabulary (docblock above).
            $table->string('disposition', 30)->default('pending');
            $table->unsignedBigInteger('disposition_by')->nullable();
            $table->timestamp('disposition_at')->nullable();
            $table->text('disposition_notes')->nullable();

            // Report lifecycle: pending → verified → inspected → disposed.
            $table->string('status', 20)->default('pending');

            $table->foreign('garment_id')->references('id')->on('garments')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('reported_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('disposition_by')->references('id')->on('users')->restrictOnDelete();

            // docs/20 §5.1 binding index plan:
            // - garment trail / damage-history reads
            $table->index('garment_id', 'idx_damage_reports_garment');
            // - inspection board / disposition console (branch + status filter)
            $table->index(['branch_id', 'status'], 'idx_damage_reports_branch_status');
            // - list default ordering (reported_at DESC)
            $table->index('reported_at', 'idx_damage_reports_reported_at');
            // - disposition filter
            $table->index('disposition', 'idx_damage_reports_disposition');
        });

        DB::statement(
            'ALTER TABLE damage_reports ADD CONSTRAINT damage_reports_disposition_check '
            ."CHECK (disposition IN ('pending','send_to_main','repair','return_to_supplier',"
            ."'clearance','keep_damaged','dispose','rejected_by_supplier'))"
        );

        DB::statement(
            'ALTER TABLE damage_reports ADD CONSTRAINT damage_reports_status_check '
            ."CHECK (status IN ('pending','verified','inspected','disposed'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('damage_reports');
    }
};
