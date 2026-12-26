<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create expenses — the WF-22 expense document (Session 6.1 data model;
 * the flow lands in 6.5 — docs/23 §Session 6.1 deliverable 1, docs/03
 * §3.14 EXACTLY).
 *
 * Columns are docs/03 §3.14 verbatim:
 *
 *  - expense_number — UNIQUE; EXP-{YY}-{NNNNN} via ExpenseNumberService
 *    (advisory offset 9000007) in 6.5 — the column exists here, the
 *    numbering service is that session's deliverable.
 *  - category VARCHAR(100) — free-text operational category (docs/03
 *    defines no enum; the docs/03-compatible choice — no speculative
 *    CHECK vocabulary).
 *  - amount / expense_date — the money fact and its operational day
 *    (FY-scoped numbering resolves against expense_date in 6.5).
 *  - evidence_path — the PRIVATE-disk path (never public — docs/23 §3.7
 *    decision 9; the download is an authorized controller route in 6.5).
 *  - status CHECK ('pending','approved','rejected') with the docs/03
 *    DEFAULT 'pending' — approval is the MONEY event (6.5: one `expense`
 *    debit on the branch account); rejection moves no money.
 *
 * NO useCurrent() (decision 16): submitted_at/created_at are stamped
 * APP-SIDE by 6.5's service — the docs/03 DEFAULT NOW() is superseded by
 * the binding app-side timestamp discipline.
 *
 * Indexes (docs/24 §5.1 binding plan): idx_expenses_branch_date (the
 * docs/03 §3.14-named index — BINDING) + idx_expenses_status (the
 * approval queue).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();

            $table->string('expense_number', 50)->unique();

            $table->unsignedBigInteger('branch_id');
            $table->string('category', 100);
            $table->decimal('amount', 12, 2);
            $table->date('expense_date');

            $table->text('description')->nullable();
            $table->text('evidence_path')->nullable();

            $table->unsignedBigInteger('submitted_by');

            // App-side stamps (decision 16 — no useCurrent()).
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();

            // docs/03 DEFAULT 'pending'; CHECK below.
            $table->string('status', 20)->default('pending');

            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('submitted_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('rejected_by')->references('id')->on('users')->restrictOnDelete();

            // docs/03 §3.14 idx_expenses_branch_date (BINDING) — expense
            // lists (branch-scoped, day-ordered).
            $table->index(['branch_id', 'expense_date'], 'idx_expenses_branch_date');
            // docs/24 §5.1 — the approval queue.
            $table->index(['status', 'submitted_at'], 'idx_expenses_status');
        });

        DB::statement(
            'ALTER TABLE expenses ADD CONSTRAINT expenses_status_check '
            ."CHECK (status IN ('pending','approved','rejected'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
