<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session 4.3 (docs/17 §4.3): persistent manual-release flags on
 * online_order_items.
 *
 * The manual reservation release (`online.reservation.release` — the ONLY
 * non-transfer-lifecycle release path, ADR-008) leaves the ORDER and the
 * transfer request rows untouched and keeps the item status
 * `transfer_requested` (docs/03's enum is deliberately not extended — that
 * would require an ADR). The release is therefore recorded as explicit,
 * queryable flag columns on the item itself:
 *
 *   - reservation_released_at     when the supervisor released the garment
 *   - reservation_released_by     WHO released (FK users, null on delete)
 *   - reservation_release_reason  the mandatory reason (required by the
 *                                 service; never null when released_at set)
 *
 * These columns are the concrete implementation of docs/17 §4.3's "item
 * flagged" deliverable and the data source for the 4.4 order view ("this
 * item's reservation was released by X on <date>: <reason>"). Order
 * cancellation (TransferService::cancel path) does NOT set them — the
 * transfer-lifecycle release keeps its own audit trail
 * (`transfer.cancel` + `reservation_release` movements); the flag columns
 * belong exclusively to the manual release path.
 *
 * Additive and nullable — no backfill needed (no items can be released
 * before this session exists).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_order_items', function (Blueprint $table) {
            $table->timestamp('reservation_released_at')->nullable();
            $table->unsignedBigInteger('reservation_released_by')->nullable();
            $table->string('reservation_release_reason', 500)->nullable();

            $table->foreign('reservation_released_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('online_order_items', function (Blueprint $table) {
            $table->dropForeign(['reservation_released_by']);
            $table->dropColumn(['reservation_released_at', 'reservation_released_by', 'reservation_release_reason']);
        });
    }
};
