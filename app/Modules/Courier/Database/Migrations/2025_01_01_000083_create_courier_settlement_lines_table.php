<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the courier_settlement_lines table (WF-16 — Session 4.8,
 * docs/03 §3.11) with THREE indexes beyond the bare schema:
 *
 * 1. idx_settlement_lines_order — the docs/18 §5.1 FINDING (binding on
 *    this session): docs/03 §3.11 defines no index on online_order_id;
 *    settlement screens and the investigation queries follow lines back
 *    to their orders by FK lookup. Landed here in the module migration.
 *
 * 2. idx_settlement_lines_tracking_ref — the same §5.1 finding: WF-16
 *    step 3 matches lines by tracking text (or order number) — the
 *    candidate-match lookup reads by courier_tracking_ref.
 *
 * 3. courier_settlement_lines_order_claim_unique — the PARTIAL UNIQUE
 *    INDEX that enforces "an order settles at most once" at the database
 *    level (docs/17 §4.8 deliverable 2): at most ONE line across the
 *    WHOLE table may claim an order with match_status IN
 *    ('matched','short','excess'). A duplicate-status line references the
 *    same order freely (the investigative record of the double claim) and
 *    unmatched lines carry NULL order ids (NULLs are distinct in unique
 *    indexes — no interference). This index is the race-safe backstop
 *    behind the service's row-locked re-verification: even a bug-raced
 *    concurrent confirmation cannot double-settle an order — the loser's
 *    INSERT fails 23505 and its transaction rolls back whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('courier_settlement_id');
            $table->unsignedBigInteger('online_order_id')->nullable(); // NULL = unmatched line

            $table->string('courier_tracking_ref', 100)->nullable(); // free-text (ADR-011)
            $table->decimal('cod_collected', 12, 2)->nullable();
            $table->decimal('courier_charge', 12, 2)->nullable();
            $table->decimal('cod_fee', 12, 2)->nullable();
            $table->decimal('net_amount', 12, 2)->nullable();
            $table->string('match_status', 20);

            $table->timestamps();

            $table->foreign('courier_settlement_id')->references('id')->on('courier_settlements')->cascadeOnDelete();
            // Orders are never deleted (nullOnDelete is the safe no-op
            // choice — the same convention as transfer_requests.online_order_id).
            $table->foreign('online_order_id')->references('id')->on('online_orders')->nullOnDelete();

            // docs/18 §5.1 finding — the two settlement-matching indexes.
            $table->index('online_order_id', 'idx_settlement_lines_order');
            $table->index('courier_tracking_ref', 'idx_settlement_lines_tracking_ref');
        });

        DB::statement(
            'ALTER TABLE courier_settlement_lines ADD CONSTRAINT courier_settlement_lines_status_check '
            ."CHECK (match_status IN ('matched','unmatched','short','excess','duplicate'))"
        );

        // The one-claim-per-order backstop (see docblock item 3).
        DB::statement(
            'CREATE UNIQUE INDEX courier_settlement_lines_order_claim_unique'
            .' ON courier_settlement_lines (online_order_id)'
            .' WHERE online_order_id IS NOT NULL'
            ." AND match_status IN ('matched','short','excess')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_settlement_lines');
    }
};
