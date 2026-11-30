<?php

namespace Database\Seeders;

use App\Modules\Courier\Models\CashAccount;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use Illuminate\Database\Seeder;

class BranchSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Creates the initial business structure:
     * - Main Branch (head office + central warehouse + retail)
     * - B1, B2, B3 (physical retail branches)
     * - Online channel (non-stock-holding sales channel)
     *
     * Each branch gets a default stock location.
     *
     * Session 4.8 (WF-16 — docs/17 §3.6 decision 5): the ONLINE CHANNEL
     * branch also gets its minimal cash account (type 'online_channel') —
     * the credit target of every courier settlement's net amount. This is
     * the ONLY cash surface Phase 4 seeds (full cash management —
     * salesperson/branch accounts, handovers, closings — is Phase 6, and
     * its accounts will come from Phase 6's own seeders/migrations).
     * firstOrCreate keeps the seeder idempotent across re-runs.
     */
    public function run(): void
    {
        $branches = [
            [
                'code' => 'M',
                'name' => 'Main Branch',
                'type' => 'main',
                'address' => 'Main office address',
                'phone' => null,
                'is_online_channel' => false,
            ],
            [
                'code' => 'B1',
                'name' => 'Branch 1',
                'type' => 'physical',
                'address' => null,
                'phone' => null,
                'is_online_channel' => false,
            ],
            [
                'code' => 'B2',
                'name' => 'Branch 2',
                'type' => 'physical',
                'address' => null,
                'phone' => null,
                'is_online_channel' => false,
            ],
            [
                'code' => 'B3',
                'name' => 'Branch 3',
                'type' => 'physical',
                'address' => null,
                'phone' => null,
                'is_online_channel' => false,
            ],
            [
                'code' => 'ONLINE',
                'name' => 'Online Sales Channel',
                'type' => 'online',
                'address' => null,
                'phone' => null,
                'is_online_channel' => true,
            ],
        ];

        foreach ($branches as $branchData) {
            $branch = Branch::firstOrCreate(
                ['code' => $branchData['code']],
                $branchData
            );

            // Create default stock location for each branch
            $locationType = $branch->is_online_channel ? 'online_transient' : 'retail';

            StockLocation::firstOrCreate(
                ['branch_id' => $branch->id, 'code' => 'DEFAULT'],
                [
                    'name' => $branch->name.' - Default Location',
                    'type' => $locationType,
                    'is_active' => true,
                ]
            );
        }

        // The online channel's cash account (Session 4.8 — the WF-16
        // credit target). Created only for the online-channel branch: the
        // account_type CHECK (migration 000080) accepts 'online_channel'
        // alone until Phase 6 introduces the other account kinds.
        $onlineBranch = Branch::where('is_online_channel', true)->first();

        if ($onlineBranch) {
            CashAccount::firstOrCreate(
                [
                    'account_type' => CashAccount::TYPE_ONLINE_CHANNEL,
                    'branch_id' => $onlineBranch->id,
                ],
                [
                    'current_balance' => 0,
                    'is_active' => true,
                ]
            );
        }
    }
}
