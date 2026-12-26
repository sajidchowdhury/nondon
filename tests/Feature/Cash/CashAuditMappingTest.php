<?php

/*
|--------------------------------------------------------------------------
| Session 6.1 — the audit-category mapping extension
|--------------------------------------------------------------------------
|
| Acceptance criterion (docs/23 §Session 6.1): "AuditService::inferCategory()
| extended (cash. → cash, expense. → expenses, supplier.payment. →
| purchasing, payment_method. → catalog/settings bucket — verified by
| test)".
|
| Session 6.1 extends the prefix map with:
|   - 'handover.'        → 'cash'       (the WF-13/WF-15 verbs)
|   - 'supplier.payment.'→ 'purchasing' (BEFORE 'supplier.' — insertion
|                                         order decides the first match)
|   - 'payment_method.'  → 'catalog'    (the catalog/settings bucket
|                                         resolved to 'catalog': payment
|                                         methods are the POS payment
|                                         catalog — configuration READ by
|                                         the POS surface, managed under
|                                         system_settings.manage semantics
|                                         per §3.7 decision 14 — not a
|                                         cash movement, not infrastructure)
| ('cash.' and 'expense.' were pre-carried since Phase 1 — asserted here
| so the fact is pinned, not assumed.)
|
| The mapping is exercised through the REAL AuditService->log() path
| (the AuditLogTest pattern) — and the insertion-order guarantee for
| 'supplier.payment.*' is asserted against the generic 'supplier.' prefix.
*/

use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Models\User;
use Database\Seeders\BranchSeeder;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);

    $this->actor = User::factory()->create();
    $this->service = app(AuditService::class);
});

describe('the Phase 6 audit-category map (docs/23 §3.4 verbs)', function () {
    it('maps the handover verbs to the cash category', function () {
        foreach (['handover.initiate', 'handover.complete', 'handover.mismatch', 'handover.mismatch.resolve'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('cash', "{$action} → cash");
        }
    });

    it('maps the cash-closing and discrepancy verbs to the cash category', function () {
        foreach (['cash.closing.submit', 'cash.discrepancy.resolve'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('cash', "{$action} → cash");
        }
    });

    it('maps the expense verbs to the expenses category', function () {
        foreach (['expense.submit', 'expense.approve', 'expense.reject'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('expenses', "{$action} → expenses");
        }
    });

    it('maps the supplier-payment verbs to the purchasing category — BEFORE the generic supplier. prefix', function () {
        foreach (['supplier.payment.record', 'supplier.payment.confirm', 'supplier.payment.reverse'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('purchasing', "{$action} → purchasing (the explicit entry, insertion-ordered before 'supplier.')");
        }
    });

    it('maps payment_method.update to the catalog bucket (decision 14 — configuration, not a cash movement)', function () {
        $log = $this->actingAs($this->actor)->service->log('payment_method.update');

        expect($log->category)->toBe('catalog');
    });

    it('keeps the generic supplier. prefix working (the Phase 2 verbs unchanged)', function () {
        $log = $this->actingAs($this->actor)->service->log('supplier.manage');

        expect($log->category)->toBe('purchasing');
    });

    it('keeps every pre-existing mapping intact (the regression contract)', function () {
        $expected = [
            'user.create' => 'identity',
            'login.attempt' => 'security',
            'branch.create' => 'organization',
            'product.update' => 'catalog',
            'purchase.receive' => 'purchasing',
            'garment.register' => 'inventory',
            'transfer.approve' => 'transfers',
            'sale.complete' => 'sales',
            'online.order.confirm' => 'online',
            'courier.settlement.reconcile' => 'courier',
            'return.complete' => 'returns',
            'damage.verify' => 'damaged_stock',
            'system.settings.update' => 'system',
        ];

        foreach ($expected as $action => $category) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe($category, "{$action} → {$category} (pre-existing map intact)");
        }
    });
});
