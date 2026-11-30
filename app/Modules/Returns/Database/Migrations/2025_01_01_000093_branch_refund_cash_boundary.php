<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The WF-10 refund cash boundary (Session 5.4 — docs/19 §Session 5.4
 * deliverable 2, docs/19 §3.7 decision 3, docs/20 §4.3 crux C).
 *
 * Three changes, one commit:
 *
 *  1. WIDEN cash_accounts.account_type CHECK to add 'branch' — the CHECK
 *     grows with the first real need, never speculatively (the Phase 4
 *     precedent, migration 000080's docblock promised exactly this for
 *     the first Phase 5/6 account kind). Physical-branch refunds need a
 *     branch account: WF-10 step 5b "debit salesperson's or branch cash
 *     account" is implemented as the BRANCH account debit — salesperson-
 *     level accounts, handovers and closings stay Phase 6
 *     (@deferred(Phase 6)). The UNIQUE(account_type, branch_id)
 *     constraint (migration 000080) guarantees one account per branch.
 *
 *  2. SEED one 'branch' account per active physical branch
 *     (firstOrCreate, idempotent — the BranchSeeder pattern; the
 *     online-channel account already exists from Phase 4). firstOrCreate
 *     makes this migration safe on any database state: re-runs are
 *     impossible (migrations run once) and the BranchSeeder carries the
 *     same idempotent creation for fresh installs and the concurrency
 *     suites that migrate without seeding.
 *
 *  3. ADD returns.refund_reference (nullable VARCHAR(100)) — the WF-10
 *     step 5c "If digital: record reference number" storage. docs/03
 *     §3.9 defines refund_method but no reference column; the digital
 *     refund reference (bKash/Nagad/bank transaction id) is a REAL
 *     workflow need recorded on the return row, not speculative schema —
 *     the same docs/03-compatible forward-column extension the phase
 *     already used twice in 5.1 (replacement_sale_invoice_id,
 *     completed_at).
 *
 * The refund LEDGER vocabulary needs NO migration: 'refund_disbursement'
 * is already in the Phase 4 cash_transactions type CHECK (migration
 * 000081) — Phase 5 never alters that CHECK (docs/20 §4.3 decision 1).
 *
 * Balance-mirror note (documented, tested): current_balance is the
 * fast-read mirror of the cash_transactions ledger and its ONLY mutators
 * are the sanctioned writers (CourierSettlementService credits; from this
 * session ReturnService debits). A branch account's mirror may sit BELOW
 * zero until Phase 6's sale_collection / handover writers record the cash
 * a branch physically holds — the minimal-cash hand-off is deliberate
 * (docs/19 §3.7 decision 3) and debits are never refused for balance.
 *
 * @deferred(Phase 6) salesperson account types ('salesperson' stays OUT
 * of the CHECK until Phase 6's handover workflow needs it — the same
 * first-real-need rule this widening follows for 'branch').
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Widen the account_type CHECK: online_channel + branch.
        DB::statement('ALTER TABLE cash_accounts DROP CONSTRAINT cash_accounts_type_check');
        DB::statement(
            'ALTER TABLE cash_accounts ADD CONSTRAINT cash_accounts_type_check '
            ."CHECK (account_type IN ('online_channel','branch'))"
        );

        // 2. One 'branch' account per active physical branch (idempotent —
        //    the BranchSeeder pattern; Main Branch is a physical branch:
        //    head office + central warehouse + retail floor).
        $physicalBranches = DB::table('branches')
            ->where('is_active', true)
            ->where('is_online_channel', false)
            ->orderBy('id')
            ->get(['id']);

        foreach ($physicalBranches as $branch) {
            $exists = DB::table('cash_accounts')
                ->where('account_type', 'branch')
                ->where('branch_id', $branch->id)
                ->exists();

            if (! $exists) {
                DB::table('cash_accounts')->insert([
                    'account_type' => 'branch',
                    'branch_id' => $branch->id,
                    'current_balance' => 0,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // 3. The WF-10 step 5c digital-refund reference column.
        Schema::table('returns', function ($table) {
            $table->string('refund_reference', 100)->nullable()->after('refund_method');
        });
    }

    public function down(): void
    {
        Schema::table('returns', function ($table) {
            $table->dropColumn('refund_reference');
        });

        // Branch accounts created here are removed with the table's owning
        // migration (000080 drops the whole table); the CHECK reverts.
        DB::statement('ALTER TABLE cash_accounts DROP CONSTRAINT cash_accounts_type_check');
        DB::statement(
            'ALTER TABLE cash_accounts ADD CONSTRAINT cash_accounts_type_check '
            ."CHECK (account_type IN ('online_channel'))"
        );
    }
};
