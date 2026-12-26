<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create cash_handovers — the WF-13 custody document (Session 6.1 data
 * model; the flow lands in 6.2 — docs/23 §Session 6.1 deliverable 1,
 * docs/03 §3.10 EXACTLY).
 *
 * Columns are docs/03 §3.10 verbatim:
 *
 *  - from_user_id / to_user_id — the salesperson handing over and the
 *    supervisor receiving (the dual-confirmation pair; 6.2's service
 *    refuses a self-receive).
 *  - salesperson_entered_amount / supervisor_entered_amount — BOTH sides'
 *    entered counts, stored side by side, never overwritten (WF-13's
 *    honest-record rule). A PENDING row carries supervisor_entered_amount
 *    = 0 as an explicit placeholder until receive() writes the counted
 *    value (docs/03 declares the column NOT NULL — the placeholder is
 *    documented here so 6.2 implements it knowingly; the GENERATED
 *    discrepancy of a pending row is never read — status gates it).
 *  - discrepancy_amount — GENERATED ALWAYS AS (salesperson -
 *    supervisor) STORED: the discrepancy is DERIVED fact, never writable.
 *  - status CHECK ('pending','matched','mismatched','resolved') — the
 *    WF-13 → WF-15 lifecycle; resolution fields (resolution_notes,
 *    resolved_by, resolved_at) stay untouched until 6.4's resolveMismatch.
 *  - salesperson_confirmed_at / supervisor_confirmed_at — both
 *    confirmation timestamps per docs/03.
 *
 * NO number column: docs/03 defines none for handovers (the document is
 * located by id + branch + status; speculative columns rejected — docs/23
 * §Session 6.1 deliverable 1).
 *
 * NO useCurrent() anywhere (docs/23 §3.7 decision 16 — the 5.9
 * reported_at lesson): created_at is stamped APP-SIDE by 6.2's service.
 *
 * Index (docs/24 §5.1 binding plan): idx_cash_handovers_branch_status —
 * the pending-handover queue lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_handovers', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('from_user_id'); // the salesperson
            $table->unsignedBigInteger('to_user_id');   // the supervisor
            $table->unsignedBigInteger('branch_id');

            $table->decimal('salesperson_entered_amount', 12, 2);
            $table->decimal('supervisor_entered_amount', 12, 2);

            // CHECK below — 'pending' | 'matched' | 'mismatched' | 'resolved'.
            // docs/03 declares no DEFAULT: the initiating service writes
            // 'pending' explicitly.
            $table->string('status', 20);

            $table->timestamp('salesperson_confirmed_at')->nullable();
            $table->timestamp('supervisor_confirmed_at')->nullable();

            $table->text('resolution_notes')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();

            // App-side stamp (decision 16 — no DB default).
            $table->timestamp('created_at')->nullable();

            $table->foreign('from_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('to_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('resolved_by')->references('id')->on('users')->restrictOnDelete();

            // docs/24 §5.1 — the pending-handover queue (branch-scoped,
            // status-filtered, newest first).
            $table->index(['branch_id', 'status', 'created_at'], 'idx_cash_handovers_branch_status');
        });

        // The GENERATED discrepancy column (docs/03 §3.10) — Blueprint has
        // no GENERATED support; plain DDL, the 5.1 partial-index pattern.
        DB::statement(
            'ALTER TABLE cash_handovers ADD COLUMN discrepancy_amount NUMERIC(12,2) '
            .'GENERATED ALWAYS AS (salesperson_entered_amount - supervisor_entered_amount) STORED'
        );

        DB::statement(
            'ALTER TABLE cash_handovers ADD CONSTRAINT cash_handovers_status_check '
            ."CHECK (status IN ('pending','matched','mismatched','resolved'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_handovers');
    }
};
