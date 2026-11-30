<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the returns table (Session 5.1 — docs/19 §Session 5.1 deliverable 1).
 *
 * Exact columns per docs/03 §3.9, plus the TWO documented extensions the
 * session plan adds (created once here to avoid a second migration touching
 * a hot table — the Phase 4 forward-column precedent):
 *
 *  - replacement_sale_invoice_id (docs/19 §3.7 decision 6, docs/20 §4.1
 *    crux A): an exchange is TWO ordinary documents linked by one column —
 *    the return processed through WF-10 plus a NEW, ordinary POS sale.
 *    Unused until Session 5.4 creates the link after both documents succeed.
 *  - completed_at: the refund workflow's completion timestamp (docs/19
 *    §3.7 decision 11 — refund_status is a real two-phase state machine;
 *    approved_at alone cannot mark completion).
 *
 * NO business flow writes this table in Session 5.1 — data model only.
 * Every index below is the docs/20 §5.1 BINDING index plan for the phase's
 * read-heavy screens; the return_number UNIQUE backstop makes duplicate
 * numbers structurally impossible even under a service bug.
 *
 * @deferred(Phase 6) salesperson-level refund debits (handover/closing
 * machinery) — refunds carry branch_id + processed_by attribution only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_number', 50)->unique();
            $table->string('return_type', 20); // CHECK physical_pos|online below

            $table->unsignedBigInteger('original_sale_invoice_id')->nullable();
            $table->unsignedBigInteger('original_online_order_id')->nullable();
            $table->unsignedBigInteger('branch_id'); // processing branch
            $table->unsignedBigInteger('processed_by');
            $table->unsignedBigInteger('customer_id')->nullable();

            $table->decimal('total_refund_amount', 12, 2);
            $table->string('refund_method', 30)->nullable(); // payment_methods.name vocabulary
            $table->string('refund_status', 20)->default('pending'); // CHECK below

            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->string('return_reason', 255)->nullable();
            $table->boolean('is_defective')->default(false);

            // Documented extensions (docblock above).
            $table->unsignedBigInteger('replacement_sale_invoice_id')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->foreign('original_sale_invoice_id')->references('id')->on('sale_invoices')->restrictOnDelete();
            $table->foreign('original_online_order_id')->references('id')->on('online_orders')->restrictOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('processed_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('replacement_sale_invoice_id')->references('id')->on('sale_invoices')->restrictOnDelete();

            // docs/20 §5.1 binding index plan:
            // - return list (branch-scoped, date-ordered, paginated)
            $table->index(['branch_id', 'created_at'], 'idx_returns_branch_date');
            // - return-by-original-invoice lookups (invoice view, customer history)
            $table->index('original_sale_invoice_id', 'idx_returns_original_invoice');
            // - return-by-original-order lookups (WF-11 surfacing)
            $table->index('original_online_order_id', 'idx_returns_original_order');
            // - refund workflow queues (pending / awaiting completion)
            $table->index('refund_status', 'idx_returns_refund_status');
            // - customer-history returns section
            $table->index('customer_id', 'idx_returns_customer');
        });

        DB::statement(
            'ALTER TABLE returns ADD CONSTRAINT returns_type_check '
            ."CHECK (return_type IN ('physical_pos','online'))"
        );

        DB::statement(
            'ALTER TABLE returns ADD CONSTRAINT returns_refund_status_check '
            ."CHECK (refund_status IN ('pending','approved','rejected','completed'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('returns');
    }
};
