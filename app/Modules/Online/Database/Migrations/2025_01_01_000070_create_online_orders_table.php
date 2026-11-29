<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the online_orders table (WF-8 — Session 4.1).
 *
 * One row per online order placed by online staff on behalf of a customer
 * (orders arrive via website/Facebook and are entered manually — doc 04
 * WF-8 step 1). Creation is a PURE DOCUMENT WRITE: no reservation, no stock
 * movement, no transfer request. Availability is enforced at confirmation
 * (Session 4.2), which is what makes between-create-and-confirm races safe.
 *
 * Status enum (10 values, docs/03 §3.8):
 *   pending_confirmation → confirmed → transfers_pending → transfers_dispatched
 *   → transfers_received → courier_dispatched → delivered
 *   with cancelled / returned / refund_pending as side exits (4.3/4.6/Phase 5).
 *
 * Payment status enum (6 values) evolves INDEPENDENTLY of status (roadmap
 * requirement): unpaid → advance_received | cod_pending → cod_settled,
 * refunded/partially_refunded are Phase 5 exits. `payment_method` is the
 * chosen channel (advance = full advance only — docs/01 rule 22; cod).
 *
 * `advance_amount` is the ORDER-LEVEL advance field (docs/03 §3.8): for
 * advance orders it must equal total_amount (full advance only); for COD it
 * stays 0. The actual RECORDING of the payment (state change + evidence
 * columns advance_payment_method/advance_payment_reference/advance_received_at)
 * happens in Session 4.7 — the three columns are created once here so a hot
 * table never needs a second ALTER later. They are unused until 4.7.
 *
 * Courier name/tracking are free-text notes (ADR-011 — no courier API).
 *
 * Migration ordering (docs/03 §9.1): step 10 — customers (7), transfers (8)
 * and sales (9) exist before this table. transfer_requests.online_order_id
 * (the Phase 3 forward-compat column) gets its FK here — the referenced
 * table now exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 50)->unique(); // ORD-25-00001

            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('online_staff_id');

            $table->string('status', 30)->default('pending_confirmation');
            $table->string('payment_status', 20)->default('unpaid');
            $table->string('payment_method', 20)->nullable(); // advance | cod

            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);

            $table->string('courier_name', 100)->nullable();            // free-text (ADR-011)
            $table->string('courier_tracking_number', 100)->nullable(); // free-text (ADR-011)
            $table->timestamp('courier_dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('cancellation_reason')->nullable();

            // Session 4.7 payment-recording evidence columns (created now to
            // avoid altering a hot table later; unused until 4.7).
            $table->string('advance_payment_method', 30)->nullable();
            $table->string('advance_payment_reference', 100)->nullable();
            $table->timestamp('advance_received_at')->nullable();

            $table->timestamps();

            $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
            $table->foreign('online_staff_id')->references('id')->on('users')->restrictOnDelete();

            $table->index('status', 'idx_online_orders_status');
            $table->index('customer_id', 'idx_online_orders_customer');
        });

        // PostgreSQL CHECK constraints for the status enums (docs/03 §3.8).
        // MySQL/SQLite would ignore these; PostgreSQL enforces them.
        DB::statement(
            'ALTER TABLE online_orders ADD CONSTRAINT online_orders_status_check '
            ."CHECK (status IN ('pending_confirmation','confirmed','transfers_pending',"
            ."'transfers_dispatched','transfers_received','courier_dispatched',"
            ."'delivered','returned','cancelled','refund_pending'))"
        );
        DB::statement(
            'ALTER TABLE online_orders ADD CONSTRAINT online_orders_payment_status_check '
            ."CHECK (payment_status IN ('unpaid','advance_received','cod_pending',"
            ."'cod_settled','refunded','partially_refunded'))"
        );
        DB::statement(
            'ALTER TABLE online_orders ADD CONSTRAINT online_orders_payment_method_check '
            ."CHECK (payment_method IN ('advance','cod'))"
        );

        // transfer_requests.online_order_id was created (nullable, no FK) in
        // Phase 3 as a forward-compat column; its migration docblock defers
        // the FK to "when online_orders is created" — this is that moment.
        // Orders are never deleted; nullOnDelete is the safe no-op choice.
        Schema::table('transfer_requests', function (Blueprint $table) {
            $table->foreign('online_order_id')->references('id')->on('online_orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transfer_requests', function (Blueprint $table) {
            $table->dropForeign(['online_order_id']);
        });

        Schema::dropIfExists('online_orders');
    }
};
