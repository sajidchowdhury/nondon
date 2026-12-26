<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the stock_count_lines table (Session 7.1 — docs/25 §Session 7.1
 * deliverable 1; docs/03 §3.12 EXACTLY).
 *
 * docs/03 keeps `garment_id` NULLABLE — an unexpected garment line still
 * carries the scanned garment's id; a line with `expected_status` NULL
 * marks "unexpected" (docs/25 §3.4). One line per garment per count is the
 * idempotent-scan backstop (docs/26 §5.1): UNIQUE(stock_count_id,
 * garment_id) makes a double scan of the same barcode structurally
 * impossible even under a racing counter (7.3's scans are upserts — the
 * UNIQUE is the last line of defence).
 *
 * Documented extension column (docs/25 §Session 7.1 deliverable 1, the
 * docs/03-compatible extension precedent): `expected_location_id` — WF-17
 * step 1's snapshot records where the garment is EXPECTED to sit, so a
 * `wrong_location` discrepancy names both ends (the docs/03 schema has
 * expected_branch_id only; the physical_location_id counterpart already
 * exists there — the expected side gains the same granularity, Appendix B.5
 * column-tracking row).
 *
 * created_at only (docs/03 — the line is written once by the snapshot /
 * scan; later scans UPDATE the existing row's physical side, never
 * re-create it). Timestamps app-side — NO useCurrent() (decision 13).
 * FKs RESTRICT except the count cascade (docs/03 literal: ON DELETE
 * CASCADE — deleting a count document removes its lines).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_count_id');
            $table->unsignedBigInteger('garment_id')->nullable();

            // The EXPECTED side — the locked truth at initiation (7.2).
            $table->string('expected_status', 30)->nullable(); // NULL marks "unexpected" (docs/25 §3.4)
            $table->unsignedBigInteger('expected_branch_id')->nullable();
            $table->unsignedBigInteger('expected_location_id')->nullable(); // documented extension (docblock)

            // The PHYSICAL side — what the counter found (7.3).
            $table->string('physical_status', 30)->nullable();
            $table->unsignedBigInteger('physical_location_id')->nullable();

            $table->boolean('was_found')->default(false);
            $table->string('discrepancy_type', 20); // CHECK below
            $table->string('reason', 255)->nullable();
            $table->text('evidence_path')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->foreign('stock_count_id')->references('id')->on('stock_counts')->cascadeOnDelete();
            $table->foreign('garment_id')->references('id')->on('garments')->restrictOnDelete();
            $table->foreign('expected_branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('expected_location_id')->references('id')->on('stock_locations')->restrictOnDelete();
            $table->foreign('physical_location_id')->references('id')->on('stock_locations')->restrictOnDelete();

            // docs/26 §5.1 binding index plan:
            // - one line per garment per count — the idempotent-scan
            //   backstop (named for the raw-23505 proofs)
            $table->unique(['stock_count_id', 'garment_id'], 'uq_stock_count_lines_count_garment');
            // - a garment's count history (the lookup hooks)
            $table->index('garment_id', 'idx_stock_count_lines_garment');
        });

        DB::statement(
            'ALTER TABLE stock_count_lines ADD CONSTRAINT stock_count_lines_discrepancy_type_check '
            ."CHECK (discrepancy_type IN ('none','missing','unexpected','wrong_location','wrong_status'))"
        );

        // docs/26 §5.1: the discrepant-lines partial index (raw SQL —
        // Blueprint cannot express the WHERE clause).
        DB::statement(
            'CREATE INDEX idx_stock_count_lines_discrepancy '
            ."ON stock_count_lines (stock_count_id) WHERE discrepancy_type <> 'none'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
    }
};
