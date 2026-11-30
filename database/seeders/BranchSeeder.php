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

            // Damaged-stock holding location (Session 5.3 — docs/19 §Session
            // 5.3 deliverable 3): every stock-holding branch gets one, so the
            // disposition flow's to_location_id assignments (supplier
            // rejection re-entry, keep_damaged audit designation) always have
            // their target. The 'damaged' TYPE exists since Phase 1 — no new
            // location types (DamageService::resolveDamagedHoldingLocation is
            // the firstOrCreate robustness net for the online channel and for
            // databases provisioned before this seeder change).
            if (! $branch->is_online_channel) {
                StockLocation::firstOrCreate(
                    ['branch_id' => $branch->id, 'code' => 'DAMAGED'],
                    [
                        'name' => $branch->name.' - Damaged Stock',
                        'type' => 'damaged',
                        'is_active' => true,
                    ]
                );
            }

            // Main Branch inspection area (Session 5.3): custody confirmation
            // (the inspection_start movement) seats the garment here when Main
            // Branch takes custody of a routed damage report. Type registered
            // since Phase 1; only Main inspects.
            if ($branch->type === 'main') {
                StockLocation::firstOrCreate(
                    ['branch_id' => $branch->id, 'code' => 'INSPECTION'],
                    [
                        'name' => $branch->name.' - Inspection Area',
                        'type' => 'inspection',
                        'is_active' => true,
                    ]
                );
            }
        }

        // The online channel's cash account (Session 4.8 — the WF-16
        // credit target). Created only for the online-channel branch.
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

        // One BRANCH cash account per active physical branch (Session 5.4 —
        // docs/19 §Session 5.4 deliverable 2, docs/19 §3.7 decision 3): the
        // debit source of every physical refund's `refund_disbursement`
        // ledger row (WF-10 step 5b). Main Branch IS a physical branch
        // (head office + central warehouse + retail floor). The 5.4
        // migration creates these accounts for existing databases; this
        // firstOrCreate keeps fresh installs and the no-seed concurrency
        // suites covered — idempotent on the UNIQUE(account_type,
        // branch_id) constraint, the BranchSeeder pattern.
        Branch::where('is_active', true)
            ->where('is_online_channel', false)
            ->orderBy('id')
            ->get()
            ->each(function (Branch $branch) {
                CashAccount::firstOrCreate(
                    [
                        'account_type' => CashAccount::TYPE_BRANCH,
                        'branch_id' => $branch->id,
                    ],
                    [
                        'current_balance' => 0,
                        'is_active' => true,
                    ]
                );
            });
    }
}
