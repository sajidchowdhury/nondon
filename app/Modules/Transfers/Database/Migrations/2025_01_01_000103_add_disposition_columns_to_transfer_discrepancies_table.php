<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add the disposition columns to transfer_discrepancies (Session 7.6 —
 * docs/25 §Session 7.6 deliverable 3; docs/26 §4.7 crux G).
 *
 * Phase 3 PRE-CARRIED the resolution surface (000062: status default
 * `open`, investigated_by, resolved_by, resolution_notes). Session 7.6's
 * investigate/resolve stamps the WHO columns the workflow names
 * (docs/25 §Session 7.6: "investigated_by/at", "resolved_by/at") and
 * records the admin's decision VOCABULARY:
 *
 *   - investigated_at     when the receiving-branch supervisor opened the
 *                         investigation (open → investigating)
 *   - resolved_at         when the Main Branch Admin resolved
 *                         (investigating|open → resolved)
 *   - resolution_decision the decision vocabulary —
 *                         found_here | found_elsewhere | written_off |
 *                         no_action (CHECK below; the disposition IS a
 *                         named decision, never free text alone)
 *
 * Documentation-first (decision 8, crux G): NO column beyond the
 * decision/notes surface — the ORIGINAL missing_garment_ids /
 * excess_garment_ids are NEVER mutated; the garments' own states already
 * reflect the facts (the shortage garments went `missing` at receive —
 * Phase 3; the excess garments were received `available`); the admin's
 * per-garment adjustment decisions (7.4/7.5/7.6) are linked from the
 * resolution notes, not from any schema pointer. No DB-clock defaults —
 * every timestamp is stamped app-side (decision 13/16, the 7.1 rule).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_discrepancies', function (Blueprint $table) {
            $table->timestamp('investigated_at')->nullable()->after('investigated_by');
            $table->timestamp('resolved_at')->nullable()->after('resolved_by');
            $table->string('resolution_decision', 20)->nullable()->after('resolution_notes'); // CHECK below
        });

        DB::statement(
            'ALTER TABLE transfer_discrepancies ADD CONSTRAINT transfer_discrepancies_decision_check '
            ."CHECK (resolution_decision IN ('found_here','found_elsewhere','written_off','no_action'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE transfer_discrepancies DROP CONSTRAINT IF EXISTS transfer_discrepancies_decision_check');

        Schema::table('transfer_discrepancies', function (Blueprint $table) {
            $table->dropColumn(['investigated_at', 'resolved_at', 'resolution_decision']);
        });
    }
};
