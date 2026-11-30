<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the MINIMAL cash_accounts footprint required by WF-16 (Session 4.8,
 * docs/17 §3.6 decision 5 — the Phase 6 hand-off boundary).
 *
 * Full cash management (salesperson accounts, handovers, daily closings,
 * expenses, supplier payments, discrepancy resolution) is PHASE 6 — see the
 * commented-out CashServiceProvider slot in AppServiceProvider. Phase 4
 * creates ONLY what the courier settlement needs:
 *
 *   - ONE account row: the online-channel account (account_type
 *     'online_channel', branch-linked — seeded for the online branch by
 *     BranchSeeder), credited by every courier settlement's net amount.
 *
 * Deliberately ABSENT from this minimal table (each returns as a Phase 6
 * migration with its own session's tests — never added speculatively here):
 *   - user_id + the UNIQUE(account_type, user_id) constraint — salesperson
 *     accounts do not exist until Phase 6's handover workflow needs them.
 *   - everything else in docs/03 §3.13's cash surface (cash_handovers,
 *     cash_closings, cash_discrepancies).
 *
 * current_balance is the fast-read mirror of the cash_transactions ledger
 * (the same projection pattern as garment_current_stock); it is updated
 * ONLY inside the settlement transaction that writes the matching ledger
 * row, under a row lock on the account — the balance and its ledger row
 * can never drift apart (the writer is the only mutator).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_accounts', function (Blueprint $table) {
            $table->id();
            // 'online_channel' now; 'salesperson' / 'branch' are Phase 6
            // account types (docs/03 §3.13) — added to the CHECK when the
            // first Phase 6 account kind lands (never before).
            $table->string('account_type', 20);

            $table->unsignedBigInteger('branch_id')->nullable(); // online channel account
            $table->decimal('current_balance', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();

            // docs/03 §3.13 UNIQUE(account_type, branch_id): one account per
            // (type, branch) — duplicate online-channel accounts are
            // structurally impossible.
            $table->unique(['account_type', 'branch_id'], 'cash_accounts_type_branch_unique');
        });

        DB::statement(
            'ALTER TABLE cash_accounts ADD CONSTRAINT cash_accounts_type_check '
            ."CHECK (account_type IN ('online_channel'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_accounts');
    }
};
