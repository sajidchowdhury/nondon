<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the online_order_items table (WF-8 step 1c — Session 4.1).
 *
 * One row per garment unit ordered (ONE item = ONE garment — docs/17 §3.6
 * decision 8; there is no quantity column; two units of the same product/
 * size are two rows).
 *
 * `garment_id` is nullable: it is assigned later in the lifecycle (the
 * confirmation transfer links the garment via transfer_request_items in
 * Session 4.2; the physical garment id lands here as the order progresses).
 *
 * `source_branch_id` is NOT NULL: the system-recommended source branch is
 * stored at CREATION time (docs/17 §3.6 decision 7) — a UI aid only, never
 * trusted at write time; confirmation re-validates availability per item
 * regardless of the stored recommendation.
 *
 * `transfer_request_id` links the item to the confirmation-created transfer
 * request (ADR-006 — reservations are transfer-backed; the order-level
 * linkage is this column). Indexed for the Session 4.5 sync listeners
 * (docs/18 §5.1 — binding on this session).
 *
 * Item status enum (8 values, docs/03 §3.8): pending → transfer_requested
 * → transfer_dispatched → received_at_online → courier_dispatched →
 * delivered, with returned/refunded as Phase 5 exits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_order_items', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('online_order_id');
            $table->unsignedBigInteger('garment_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_size_id')->nullable();
            $table->unsignedBigInteger('source_branch_id');
            $table->unsignedBigInteger('transfer_request_id')->nullable();

            $table->decimal('final_price', 12, 2);
            $table->string('status', 20)->default('pending');

            $table->timestamp('created_at')->useCurrent();

            $table->foreign('online_order_id')->references('id')->on('online_orders')->cascadeOnDelete();
            $table->foreign('garment_id')->references('id')->on('garments')->restrictOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
            $table->foreign('product_size_id')->references('id')->on('product_sizes')->nullOnDelete();
            $table->foreign('source_branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('transfer_request_id')->references('id')->on('transfer_requests')->nullOnDelete();

            $table->index('online_order_id');
            $table->index('transfer_request_id'); // Session 4.5 sync lookup (docs/18 §5.1)
        });

        // PostgreSQL CHECK constraint for the 8 item-status values.
        DB::statement(
            'ALTER TABLE online_order_items ADD CONSTRAINT online_order_items_status_check '
            ."CHECK (status IN ('pending','transfer_requested','transfer_dispatched',"
            ."'received_at_online','courier_dispatched','delivered','returned','refunded'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('online_order_items');
    }
};
