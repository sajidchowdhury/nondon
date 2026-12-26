<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widen cash_accounts to the Phase 6 account surface (Session 6.1 —
 * docs/23 §Session 6.1 deliverable 1, docs/03 §3.10, docs/24 §4.5 crux E).
 *
 * Three changes, one migration:
 *
 *  1. ADD user_id (nullable, FK → users.id, restrictOnDelete) — the
 *     salesperson-account link. docs/03 §3.10: user_id is "for salesperson
 *     accounts"; branch/online accounts keep user_id NULL.
 *
 *  2. ADD UNIQUE(account_type, user_id) — one salesperson account per
 *     user, structurally impossible to duplicate. PostgreSQL NULL
 *     semantics make this safe alongside the existing
 *     UNIQUE(account_type, branch_id): every branch/online account row
 *     carries a NULL user_id (NULLs never collide), and every salesperson
 *     account carries a NULL branch_id — the two uniques partition the
 *     table by account kind without interfering.
 *
 *  3. WIDEN the account_type CHECK to ('online_channel','branch',
 *     'salesperson') — the CHECK grows with the first real need, exactly
 *     the 000093 precedent (drop + re-add; the 'salesperson' addition is
 *     the 000080 docblock's own promise: "added to the CHECK when the
 *     first Phase 6 account kind lands, never before").
 *
 * LAZY PROVISIONING (docs/23 §3.7 decision 8): this migration deliberately
 * seeds NOTHING — no bulk salesperson-account rows for existing users. An
 * account row for a user who will never hold cash is speculative data;
 * accounts are created at first touch (handover initiate, collection
 * listener, admin browser) through CashLedgerService::resolveSalespersonAccount()
 * with the unique-violation-retry pattern (two concurrent first-touches:
 * one inserts, the loser re-fetches — the CustomerService merged-duplicate
 * precedent). Fresh-install seeders stay untouched.
 *
 * MODEL MOVE (Session 6.1): the CashAccount/CashTransaction models have
 * relocated Courier/Models → App\Modules\Cash\Models per their own
 * docblock's instruction (the 000080 hand-off note) — zero behavioral
 * change, proven by the full suite.
 *
 * The LEDGER needs no migration: cash_transactions already carries the
 * full 11-type vocabulary (migration 000081) — Phase 6 never alters that
 * CHECK (the docs/20 §4.3 decision 1 rule holds).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_accounts', function (Blueprint $table) {
            // 1. The salesperson-account link (docs/03 §3.10 — nullable:
            //    branch/online accounts have no owning user).
            $table->unsignedBigInteger('user_id')->nullable()->after('branch_id');

            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();

            // 2. One salesperson account per user (NULL semantics keep the
            //    branch/online unique untouched — see docblock).
            $table->unique(['account_type', 'user_id'], 'cash_accounts_type_user_unique');
        });

        // 3. Widen the account_type CHECK (the 000093 drop + re-add pattern).
        DB::statement('ALTER TABLE cash_accounts DROP CONSTRAINT cash_accounts_type_check');
        DB::statement(
            'ALTER TABLE cash_accounts ADD CONSTRAINT cash_accounts_type_check '
            ."CHECK (account_type IN ('online_channel','branch','salesperson'))"
        );
    }

    public function down(): void
    {
        Schema::table('cash_accounts', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropUnique('cash_accounts_type_user_unique');
            $table->dropColumn('user_id');
        });

        DB::statement('ALTER TABLE cash_accounts DROP CONSTRAINT cash_accounts_type_check');
        DB::statement(
            'ALTER TABLE cash_accounts ADD CONSTRAINT cash_accounts_type_check '
            ."CHECK (account_type IN ('online_channel','branch'))"
        );
    }
};
