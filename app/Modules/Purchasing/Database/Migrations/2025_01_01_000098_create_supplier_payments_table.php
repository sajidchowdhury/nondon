<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create supplier_payments — the WF-23 payment document (Session 6.1 data
 * model; the flow lands in 6.6 — docs/23 §Session 6.1 deliverable 1,
 * docs/03 §3.15 EXACTLY).
 *
 * Columns are docs/03 §3.15 verbatim, with the plan's ONE documented
 * addition:
 *
 *  - payment_number — UNIQUE; SPAY-{YY}-{NNNNN} via
 *    SupplierPaymentNumberService (advisory offset 9000008) in 6.6.
 *  - amount — the plan's addition: CHECK (amount <> 0) — a NEGATIVE
 *    payment is the credit-note instrument (docs/23 §3.7 decision 11:
 *    supplier-return settlement = negative payment linked to a
 *    damage_report, no cash row on confirm, no speculative credit_notes
 *    table); zero is structurally meaningless (the cash-ledger amount <>
 *    0 mirror — the ledger records money that MOVED).
 *  - payment_method — the rails label (cash/bKash/Nagad/bank); the
 *    payment_method vocabulary is operational, no CHECK (docs/03 defines
 *    none).
 *  - reference_number — the transaction id for digital rails.
 *  - status CHECK ('draft','confirmed','reversed') with the docs/03
 *    DEFAULT 'draft' — confirm is the MONEY event (6.6: main-branch
 *    debit + outstanding decrement); reversal is the append-only
 *    counter-row (the original row's status flips, never deleted).
 *
 * NO useCurrent() (decision 16): confirmed_at/created_at are stamped
 * APP-SIDE by 6.6's service.
 *
 * Indexes (docs/24 §5.1 binding plan): idx_supplier_payments_supplier_date
 * (payment history) + idx_supplier_payments_status + the PARTIAL
 * idx_supplier_payments_dup_check — (supplier_id, amount, payment_date)
 * WHERE status='confirmed' — the duplicate-DETECTION lookup (6.6's
 * detector FLAGS same-day/same-amount payments for review; it never
 * blocks — decision 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();

            $table->string('payment_number', 50)->unique();

            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('purchase_id')->nullable();

            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 30);
            $table->string('reference_number', 100)->nullable();
            $table->date('payment_date');

            $table->unsignedBigInteger('recorded_by');
            $table->unsignedBigInteger('confirmed_by')->nullable();

            // App-side stamp (decision 16 — no useCurrent()).
            $table->timestamp('confirmed_at')->nullable();

            // docs/03 DEFAULT 'draft'; CHECK below.
            $table->string('status', 20)->default('draft');

            $table->text('notes')->nullable();

            // App-side stamp (decision 16).
            $table->timestamp('created_at')->nullable();

            $table->foreign('supplier_id')->references('id')->on('suppliers')->restrictOnDelete();
            $table->foreign('purchase_id')->references('id')->on('purchases')->restrictOnDelete();
            $table->foreign('recorded_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('confirmed_by')->references('id')->on('users')->restrictOnDelete();

            // docs/24 §5.1 — payment history (supplier-scoped, day-ordered).
            $table->index(['supplier_id', 'payment_date'], 'idx_supplier_payments_supplier_date');
            // docs/24 §5.1 — the confirm queue / status filters.
            $table->index('status', 'idx_supplier_payments_status');
        });

        DB::statement(
            'ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_status_check '
            ."CHECK (status IN ('draft','confirmed','reversed'))"
        );

        // The plan's amount CHECK (docs/23 §Session 6.1 deliverable 1):
        // negative = credit note (decision 11); zero is meaningless.
        DB::statement(
            'ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_amount_check '
            .'CHECK (amount <> 0)'
        );

        // The PARTIAL duplicate-detection index (docs/24 §5.1) — confirmed
        // payments only; 6.6's detector queries it to FLAG (never block).
        DB::statement(
            'CREATE INDEX idx_supplier_payments_dup_check ON supplier_payments '
            ."(supplier_id, amount, payment_date) WHERE status = 'confirmed'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payments');
    }
};
