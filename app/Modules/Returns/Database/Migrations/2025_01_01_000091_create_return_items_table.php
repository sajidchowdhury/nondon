<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the return_items table (Session 5.1 — docs/19 §Session 5.1
 * deliverable 1).
 *
 * Exact columns per docs/03 §3.9, plus the ONE documented extension:
 *
 *  - returned_at TIMESTAMPTZ nullable: when the physical garment was
 *    received back. This is NOT the return's created_at — WF-11 Path B
 *    receives the garment days before the refund completes, so the
 *    physical receipt and the refund lifecycle are separate facts
 *    (docs/19 §Session 5.1 deliverable 1).
 *
 * THE DUPLICATE-RETURN BACKSTOP (docs/19 §3.7 decision 10, docs/20 §5.1):
 * each sale_invoice_item IS one garment (no qty columns), so "the same
 * item returned twice" is exactly "the same sale_invoice_item_id
 * appearing in two return_items rows". Two PARTIAL UNIQUE indexes —
 * one per origin link column, WHERE the column IS NOT NULL — make the
 * second return of any sold line structurally impossible (SQLSTATE 23505)
 * even under a raw-SQL write racing the service guard. The service-level
 * guard (Session 5.4) gives the friendly error; these indexes are the
 * race-proof truth (the courier_settlement_lines_order_claim_unique
 * precedent).
 *
 * GARMENT-LIFETIME UNIQUENESS IS DELIBERATELY ABSENT: a garment CAN be
 * returned twice across its life (sold → returned → resold → returned
 * again). Only the per-LINE uniqueness holds. ReturnDataModelTest
 * documents this so a future session does not "fix" it backwards.
 *
 * Timestamps: docs/03 §3.9 defines created_at ONLY (no updated_at) —
 * return items are append-only facts; the model sets $timestamps = false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('return_id');
            $table->unsignedBigInteger('garment_id');

            // Exactly one origin link is populated per item — physical
            // returns link the sale line, online returns link the order
            // line. Neither is CHECK-constrained (both null is invalid
            // business-wise; the service layer owns that rule from 5.4/5.6).
            $table->unsignedBigInteger('sale_invoice_item_id')->nullable();
            $table->unsignedBigInteger('online_order_item_id')->nullable();

            $table->decimal('refund_amount', 12, 2);
            $table->string('disposition', 30)->default('restock'); // CHECK below

            // Documented extension (docblock above).
            $table->timestamp('returned_at')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->foreign('return_id')->references('id')->on('returns')->cascadeOnDelete();
            $table->foreign('garment_id')->references('id')->on('garments')->restrictOnDelete();
            $table->foreign('sale_invoice_item_id')->references('id')->on('sale_invoice_items')->restrictOnDelete();
            $table->foreign('online_order_item_id')->references('id')->on('online_order_items')->restrictOnDelete();

            // docs/20 §5.1 binding index plan:
            $table->index('return_id');
            // - garment trail + "already returned?" eligibility reads
            $table->index('garment_id', 'idx_return_items_garment');
            $table->index('sale_invoice_item_id', 'idx_return_items_invoice_item');
            $table->index('online_order_item_id', 'idx_return_items_order_item');
        });

        // The two duplicate-return backstops — partial unique indexes with
        // explicit WHERE clauses (Blueprint has no partial-index builder).
        // Names are asserted verbatim by ReturnDataModelTest against
        // information_schema.
        DB::statement(
            'CREATE UNIQUE INDEX return_items_sale_invoice_item_unique '
            .'ON return_items (sale_invoice_item_id) '
            .'WHERE sale_invoice_item_id IS NOT NULL'
        );

        DB::statement(
            'CREATE UNIQUE INDEX return_items_online_order_item_unique '
            .'ON return_items (online_order_item_id) '
            .'WHERE online_order_item_id IS NOT NULL'
        );

        DB::statement(
            'ALTER TABLE return_items ADD CONSTRAINT return_items_disposition_check '
            ."CHECK (disposition IN ('restock','damaged','return_to_main','return_to_supplier','clearance'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('return_items');
    }
};
