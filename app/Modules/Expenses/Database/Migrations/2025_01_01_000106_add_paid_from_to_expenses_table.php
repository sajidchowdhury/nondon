<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * paid_from — WHOSE cash paid the expense (the owner's decision,
     * 2026-12-29: "no need to change status here, just direct").
     *
     * An expense is now recorded AND paid in one step — the pending →
     * approve stage is gone. The money leaves the cash box that physically
     * paid it, so the booker's "cash in hand" drops the moment they book:
     *
     *   'till'   — the booker's own cash in hand (their salesperson account);
     *   'drawer' — the branch drawer (the closing account).
     *
     * NULL = a row that predates the decision. Every such row was paid from
     * the branch drawer when the admin approved it, so NULL reads as
     * 'drawer'; the column is left nullable rather than backfilled so the
     * history stays as it was written.
     *
     * The CHECK closes the vocabulary (the status CHECK's pattern) — a
     * third payer cannot appear without a migration.
     */
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('paid_from', 20)->nullable()->after('status');
        });

        DB::statement(
            'ALTER TABLE expenses ADD CONSTRAINT expenses_paid_from_check '
            ."CHECK (paid_from IN ('till','drawer'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_paid_from_check');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('paid_from');
        });
    }
};
