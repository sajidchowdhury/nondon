<?php

namespace Database\Seeders;

use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Creates the 5 core roles defined in the BRD and assigns base permissions.
     * All roles can sell (supervision/admin is an additional layer).
     */
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Define permissions grouped by module
        $permissions = $this->getPermissionDefinitions();

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(
                ['name' => $permission['name']],
                [
                    'display_name' => $permission['display_name'] ?? null,
                    'module' => $permission['module'] ?? null,
                    'description' => $permission['description'] ?? null,
                    'guard_name' => 'web',
                ]
            );
        }

        // Define roles and their permissions
        $roles = $this->getRoleDefinitions();

        foreach ($roles as $roleName => $roleConfig) {
            $role = Role::firstOrCreate(
                ['name' => $roleName],
                [
                    'display_name' => $roleConfig['display_name'],
                    'description' => $roleConfig['description'],
                    'guard_name' => 'web',
                ]
            );

            if (! empty($roleConfig['permissions'])) {
                $role->syncPermissions($roleConfig['permissions']);
            }
        }
    }

    /**
     * Get all permission definitions.
     */
    protected function getPermissionDefinitions(): array
    {
        return [
            // POS Sales
            ['name' => 'pos.sale.create', 'module' => 'sales', 'display_name' => 'Create POS Sale'],
            ['name' => 'pos.sale.complete', 'module' => 'sales', 'display_name' => 'Complete POS Sale'],
            ['name' => 'pos.discount.apply', 'module' => 'sales', 'display_name' => 'Apply Discount'],

            // Transfers
            ['name' => 'transfer.request.create', 'module' => 'transfers', 'display_name' => 'Create Transfer Request'],
            ['name' => 'transfer.approve', 'module' => 'transfers', 'display_name' => 'Approve Transfer'],
            ['name' => 'transfer.dispatch', 'module' => 'transfers', 'display_name' => 'Dispatch Transfer'],
            ['name' => 'transfer.receive', 'module' => 'transfers', 'display_name' => 'Receive Transfer'],

            // Returns
            ['name' => 'return.initiate', 'module' => 'returns', 'display_name' => 'Initiate Return'],
            ['name' => 'return.approve.limited', 'module' => 'returns', 'display_name' => 'Approve Return (within limit)'],
            ['name' => 'return.approve.unlimited', 'module' => 'returns', 'display_name' => 'Approve Return (above limit)'],

            // Damaged Stock (Phase 5 — docs/19 §3.6; registered in Session 5.1
            // with their §3.5 grants; the grants GO LIVE as the policies
            // enforce them in Sessions 5.2+)
            ['name' => 'damage.report', 'module' => 'damaged_stock', 'display_name' => 'Report Damaged Garment'],
            ['name' => 'damage.verify', 'module' => 'damaged_stock', 'display_name' => 'Verify Damage Report'],
            ['name' => 'damage.disposition', 'module' => 'damaged_stock', 'display_name' => 'Approve Damage Disposition'],

            // Cash
            ['name' => 'cash.handover.initiate', 'module' => 'cash', 'display_name' => 'Initiate Cash Handover'],
            ['name' => 'cash.handover.receive', 'module' => 'cash', 'display_name' => 'Receive Cash Handover'],
            ['name' => 'cash.closing.submit', 'module' => 'cash', 'display_name' => 'Submit Daily Cash Closing'],
            ['name' => 'cash.discrepancy.resolve', 'module' => 'cash', 'display_name' => 'Resolve Cash Discrepancy'],

            // Inventory
            ['name' => 'inventory.view.all_branches', 'module' => 'inventory', 'display_name' => 'View All Branches Stock'],
            ['name' => 'inventory.adjust.approve', 'module' => 'inventory', 'display_name' => 'Approve Stock Adjustment'],

            // Customers
            ['name' => 'customer.create', 'module' => 'customers', 'display_name' => 'Create Customer'],
            ['name' => 'customer.edit', 'module' => 'customers', 'display_name' => 'Edit Customer'],
            ['name' => 'customer.merge', 'module' => 'customers', 'display_name' => 'Merge Customers'],

            // Catalog & Pricing
            ['name' => 'product.create', 'module' => 'catalog', 'display_name' => 'Create Product'],
            ['name' => 'product.price.update', 'module' => 'catalog', 'display_name' => 'Update Prices'],

            // Purchasing
            ['name' => 'purchase.create', 'module' => 'purchasing', 'display_name' => 'Create Purchase'],
            ['name' => 'purchase.receive', 'module' => 'purchasing', 'display_name' => 'Receive Goods'],
            ['name' => 'purchase.cost.view', 'module' => 'purchasing', 'display_name' => 'View Purchase Cost'],
            ['name' => 'supplier.manage', 'module' => 'purchasing', 'display_name' => 'Manage Suppliers'],
            ['name' => 'supplier.payment.record', 'module' => 'purchasing', 'display_name' => 'Record Supplier Payment'],

            // Expenses
            ['name' => 'expense.submit', 'module' => 'expenses', 'display_name' => 'Submit Expense'],
            ['name' => 'expense.approve', 'module' => 'expenses', 'display_name' => 'Approve Expense'],

            // Online Orders
            ['name' => 'online.order.create', 'module' => 'online', 'display_name' => 'Create Online Order'],
            ['name' => 'online.order.confirm', 'module' => 'online', 'display_name' => 'Confirm Online Order'],
            ['name' => 'online.order.cancel', 'module' => 'online', 'display_name' => 'Cancel Online Order'],
            ['name' => 'online.order.dispatch', 'module' => 'online', 'display_name' => 'Dispatch Online Order'],
            ['name' => 'online.refund.approve.limited', 'module' => 'online', 'display_name' => 'Approve Online Refund (within limit)'],
            ['name' => 'online.reservation.release', 'module' => 'online', 'display_name' => 'Release Reservation'],
            ['name' => 'courier.settlement.reconcile', 'module' => 'courier', 'display_name' => 'Reconcile Courier Settlement'],

            // Stock Count
            ['name' => 'stock_count.initiate', 'module' => 'stock_count', 'display_name' => 'Initiate Stock Count'],
            ['name' => 'stock_count.freeze', 'module' => 'stock_count', 'display_name' => 'Apply Stock Count Freeze'],
            // Session 7.1 (docs/25 §3.6): the four NEW count/garment tokens —
            // a genuine docs/05 §4 matrix hole amended openly (token list +
            // matrix rows + grants + matrix tests in the SAME commit). A
            // salesperson counts but must not initiate; a supervisor submits
            // but the admin approves; the misplaced report is every staff
            // member's; the recovery submission is supervisor+.
            ['name' => 'stock_count.count', 'module' => 'stock_count', 'display_name' => 'Count Stock (scan / record findings)'],
            ['name' => 'stock_count.submit', 'module' => 'stock_count', 'display_name' => 'Submit Stock Count'],
            ['name' => 'garment.missing.report', 'module' => 'inventory', 'display_name' => 'Report Garment Missing / Misplaced'],
            ['name' => 'garment.recovery.submit', 'module' => 'inventory', 'display_name' => 'Submit Recovery Report'],

            // Reporting
            ['name' => 'report.view.own_today', 'module' => 'reporting', 'display_name' => 'View Own Today Activity'],
            ['name' => 'report.view.branch_today', 'module' => 'reporting', 'display_name' => 'View Branch Today Reports'],
            ['name' => 'report.view.all_today', 'module' => 'reporting', 'display_name' => 'View All Branches Today Reports'],
            ['name' => 'report.view.historical', 'module' => 'reporting', 'display_name' => 'View Historical Reports'],
            ['name' => 'report.view.purchase_cost', 'module' => 'reporting', 'display_name' => 'View Purchase Cost Reports'],
            ['name' => 'report.view.profit', 'module' => 'reporting', 'display_name' => 'View Profit Reports'],
            ['name' => 'report.view.audit', 'module' => 'reporting', 'display_name' => 'View Audit Logs'],

            // Admin
            ['name' => 'employee.manage', 'module' => 'admin', 'display_name' => 'Manage Employees'],
            ['name' => 'fiscal_year.manage', 'module' => 'admin', 'display_name' => 'Manage Fiscal Years'],
            ['name' => 'system_settings.manage', 'module' => 'admin', 'display_name' => 'Manage System Settings'],
        ];
    }

    /**
     * Get role definitions with their permissions.
     *
     * Per BRD: All roles can sell. Supervision/admin is an additional layer.
     */
    protected function getRoleDefinitions(): array
    {
        return [
            'main_branch_admin' => [
                'display_name' => 'Main Branch Admin',
                'description' => 'Full business authority. All modules, all branches, all dates. Also sells.',
                'permissions' => Permission::all()->pluck('name')->toArray(),
            ],

            'branch_supervisor' => [
                'display_name' => 'Branch Supervisor',
                'description' => 'Own branch operations, approvals, cash management, today-only aggregate reports. Also sells.',
                'permissions' => [
                    // Selling (all roles can sell)
                    'pos.sale.create', 'pos.sale.complete', 'pos.discount.apply',
                    // Transfers
                    'transfer.request.create', 'transfer.approve', 'transfer.dispatch', 'transfer.receive',
                    // Returns
                    'return.initiate', 'return.approve.limited',
                    // Damaged stock (supervisor verifies — WF-12 step 2)
                    'damage.report', 'damage.verify',
                    // Cash
                    'cash.handover.initiate', 'cash.handover.receive', 'cash.closing.submit',
                    // Inventory
                    'inventory.view.all_branches',
                    // Customers
                    'customer.create',
                    // Stock count
                    'stock_count.initiate', 'stock_count.freeze',
                    // Stock control (Session 7.1 — docs/25 §3.5 matrix: the
                    // supervisor counts, submits, reports misplaced and
                    // files recovery reports on their own branch)
                    'stock_count.count', 'stock_count.submit',
                    'garment.missing.report', 'garment.recovery.submit',
                    // Expenses
                    'expense.submit',
                    // Reporting (own branch, today only)
                    'report.view.own_today', 'report.view.branch_today', 'report.view.audit',
                ],
            ],

            'salesperson' => [
                'display_name' => 'Salesperson',
                'description' => 'Base selling, customer lookup, own cash, own today-only activity.',
                'permissions' => [
                    // Selling
                    'pos.sale.create', 'pos.sale.complete', 'pos.discount.apply',
                    // Inventory (view only)
                    'inventory.view.all_branches',
                    // Customers
                    'customer.create',
                    // Cash
                    'cash.handover.initiate',
                    // Returns (Session 5.1 seeder correction — docs/19 §3.5
                    // correction 1: docs/05 §4.1 "Initiate physical return —
                    // Salesperson: Yes"; the Phase 1 seeder omitted the grant
                    // because the token had no consumer until Phase 5)
                    'return.initiate',
                    // Damaged stock (floor-level reporting — all roles)
                    'damage.report',
                    // Stock control (Session 7.1 — docs/25 §3.5: a
                    // salesperson COUNTS (own branch) but never initiates,
                    // and reports a misplaced garment — any staff member can)
                    'stock_count.count', 'garment.missing.report',
                    // Reporting (own today only)
                    'report.view.own_today',
                ],
            ],

            'online_team' => [
                'display_name' => 'Online Sales Team',
                'description' => 'Online order management, refund initiation, courier operational tracking.',
                'permissions' => [
                    // Online orders
                    'online.order.create', 'online.order.confirm', 'online.order.cancel', 'online.order.dispatch',
                    // Returns (Session 5.6 seeder correction — docs/19 §3.5
                    // correction 2: docs/05 §4.1 "Initiate online return —
                    // Online Team: Yes"; the token is ONE return.initiate,
                    // policy-scoped to the online channel by
                    // ReturnPolicy::initiateOnline — §3.7 decision 12. The
                    // grant landed with the flow that first enforces it,
                    // the same rule salesperson's grant followed in 5.1.)
                    'return.initiate',
                    // Inventory (view all branches for sourcing)
                    'inventory.view.all_branches',
                    // Customers
                    'customer.create',
                    // Damaged stock (floor-level reporting — all roles; the
                    // online channel reports damage on garments in its custody)
                    'damage.report',
                    // Stock control (Session 7.1 — docs/25 §3.5: the channel
                    // counts its stock and reports misplaced garments)
                    'stock_count.count', 'garment.missing.report',
                    // Reporting (own today only)
                    'report.view.own_today',
                ],
            ],

            'online_supervisor' => [
                'display_name' => 'Online Sales Supervisor',
                'description' => 'Full online-channel authority (branch-equivalent). Online refunds, courier settlement, cash closing.',
                'permissions' => [
                    // Online orders (same as team plus refund approval)
                    'online.order.create', 'online.order.confirm', 'online.order.cancel', 'online.order.dispatch',
                    'online.refund.approve.limited', 'online.reservation.release',
                    // Returns (Session 5.6 seeder correction — docs/19 §3.5
                    // matrix row "Initiate online return: YES" for the
                    // online supervisor; the plan's correction list named
                    // only the team — the supervisor's grant was assumed
                    // branch-equivalent-present and wasn't. The §3.5 grant
                    // table is authoritative; the plan-vs-reality note is
                    // in the session commit.)
                    'return.initiate',
                    // Courier reconciliation
                    'courier.settlement.reconcile',
                    // Transfers (Session 5.7 seeder correction — the 5.6
                    // @deferred(5.7) note in OnlineReturnService: docs/05
                    // §4.1 matrix rows "Approve transfer (from own branch) /
                    // Dispatch transfer / Receive transfer" grant the online
                    // supervisor the WF-11 route-back transfer actors — the
                    // garments' trip home is approved + dispatched AT the
                    // online channel. The grant lands with the UI session
                    // that first operates them (docs/19 §2 rule 2 — never a
                    // silent omission). transfer.request.create stays OFF:
                    // route-back requests are system-created by
                    // OnlineReturnService; docs/05's "to online" creation
                    // note is the Phase 4 order flow's system-initiated
                    // path, not a manual surface.
                    'transfer.approve', 'transfer.dispatch', 'transfer.receive',
                    // Damaged stock (floor-level reporting — all roles)
                    'damage.report',
                    // Stock control (Session 7.1 — TWO corrections, docs/25
                    // §3.6): (1) the SEEDED-GRANT DRIFT — docs/05 §4 has
                    // granted the online supervisor `stock_count.initiate` /
                    // `stock_count.freeze` since Phase 1, but the seeder
                    // granted them only to admin + branch supervisor (the
                    // 7.1 correction; the matrix is the authority, the 5.7
                    // precedent for grant corrections landing with the
                    // session that first operates the flow); (2) the four
                    // new tokens — the channel counts (count), submits its
                    // counts (submit), reports misplaced garments and files
                    // recovery reports (online channel, docs/25 §3.5).
                    'stock_count.initiate', 'stock_count.freeze',
                    'stock_count.count', 'stock_count.submit',
                    'garment.missing.report', 'garment.recovery.submit',
                    // Inventory
                    'inventory.view.all_branches',
                    // Customers
                    'customer.create',
                    // Cash
                    'cash.handover.receive', 'cash.closing.submit',
                    // Expenses
                    'expense.submit',
                    // Reporting (online channel, today only)
                    'report.view.own_today', 'report.view.branch_today',
                ],
            ],
        ];
    }
}
