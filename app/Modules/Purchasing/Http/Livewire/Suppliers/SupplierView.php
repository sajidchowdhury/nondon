<?php

namespace App\Modules\Purchasing\Http\Livewire\Suppliers;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use Livewire\Component;

/**
 * SupplierView — the supplier detail (Phase 2) extended in Session 6.8 with
 * the supplier-MONEY section: the live outstanding balance, the payment
 * history (WF-23) and the received purchases with their cost — the purchase
 * picker's data for a new payment. ZERO business logic.
 *
 * Admin-only by SupplierPolicy::view (docs/05 §4.1: "Only Main Branch
 * communicates with suppliers") — the §4.1 supplier-info wall holds for the
 * new section by construction; the sensitive fields are revealed through
 * withSensitiveInfo() only inside this admin-gated mount, and the view is
 * access-audited (logDataAccess) as before.
 */
class SupplierView extends Component
{
    public Supplier $supplier;

    public function mount(Supplier $supplier): void
    {
        $this->authorize('view', $supplier);

        // Make sensitive fields visible for the admin viewing the detail.
        // This is safe because mount() is gated by the 'view' policy (admin only).
        $supplier->withSensitiveInfo();

        $this->supplier = $supplier;

        // Security §4.3: access to restricted supplier data is itself
        // audit-logged (who viewed which supplier, when, from where).
        app(AuditService::class)->logDataAccess('supplier_info', 'supplier', $supplier->id);
    }

    public function render()
    {
        // The received purchases (the accrual's numbers visible) — the
        // purchase picker's data for a new payment; the latest 25.
        $purchases = Purchase::query()
            ->where('supplier_id', $this->supplier->id)
            ->whereIn('status', [Purchase::STATUS_RECEIVED, Purchase::STATUS_PARTIALLY_RECEIVED])
            ->withCount('items')
            ->withSum('items as received_quantity', 'received_quantity')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $payments = SupplierPayment::query()
            ->where('supplier_id', $this->supplier->id)
            ->with(['confirmer:id,username,full_name', 'purchase:id,purchase_number'])
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return view('livewire.purchasing.suppliers.view', [
            'supplier' => $this->supplier,
            'purchases' => $purchases,
            'payments' => $payments,
            'canRecordPayment' => auth()->user()?->can('record', SupplierPayment::class) ?? false,
        ])->layout('layouts.app');
    }
}
