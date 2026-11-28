<?php

namespace App\Modules\Customers\Http\Livewire\Customers;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Identity\Models\User;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * CustomerMerge — admin-only duplicate merge UI (WF-25, Session 3.10).
 *
 * Two customer pickers (primary + duplicate) with side-by-side summaries.
 * On confirm, CustomerService::merge() re-links the duplicate's sale
 * invoices to the primary, marks the duplicate inactive, and audits.
 */
#[Title('Merge Customers')]
class CustomerMerge extends Component
{
    public ?int $primaryId = null;

    public ?int $duplicateId = null;

    public string $searchPrimary = '';

    public string $searchDuplicate = '';

    public bool $confirming = false;

    public function mount(): void
    {
        $this->authorize('merge', Customer::class);
    }

    public function updatedSearchPrimary(): void
    {
        // Re-computed in render(); nothing to reset.
    }

    public function updatedSearchDuplicate(): void
    {
        // Re-computed in render(); nothing to reset.
    }

    public function selectPrimary(int $customerId): void
    {
        $this->primaryId = $customerId;
        $this->searchPrimary = '';
        $this->confirming = false;
    }

    public function selectDuplicate(int $customerId): void
    {
        $this->duplicateId = $customerId;
        $this->searchDuplicate = '';
        $this->confirming = false;
    }

    public function clearPrimary(): void
    {
        $this->primaryId = null;
        $this->confirming = false;
    }

    public function clearDuplicate(): void
    {
        $this->duplicateId = null;
        $this->confirming = false;
    }

    public function confirmMerge(CustomerService $customerService): void
    {
        $this->authorize('merge', Customer::class);

        if (! $this->primaryId || ! $this->duplicateId) {
            $this->addError('merge', __('Select both a primary and a duplicate customer.'));

            return;
        }

        $primary = Customer::findOrFail($this->primaryId);
        $duplicate = Customer::findOrFail($this->duplicateId);

        /** @var User $admin */
        $admin = auth()->user();

        $primary = $customerService->merge($primary, $duplicate, $admin);

        session()->flash('success', __(
            'Customer :duplicate merged into :primary.',
            ['duplicate' => $duplicate->phone, 'primary' => $primary->phone],
        ));

        $this->redirect(route('customers.show', $primary), navigate: true);
    }

    public function render(CustomerService $customerService)
    {
        $this->authorize('merge', Customer::class);

        /** @var User $admin */
        $admin = auth()->user();

        // Picker results: active customers only, PII scope applied (admin sees all).
        $primaryResults = $customerService->search($this->searchPrimary, $admin)
            ->reject(fn (Customer $c) => $c->id === $this->duplicateId || $c->id === $this->primaryId);

        $duplicateResults = $customerService->search($this->searchDuplicate, $admin)
            ->reject(fn (Customer $c) => $c->id === $this->duplicateId || $c->id === $this->primaryId);

        // Suggested duplicates (same name + same 5-digit phone prefix).
        $suggestions = $customerService->getPossibleDuplicates($admin);

        $primary = $this->primaryId ? Customer::with('mergedFrom')->find($this->primaryId) : null;
        $duplicate = $this->duplicateId ? Customer::find($this->duplicateId) : null;

        // Side-by-side summaries: phone, name, sale count, last sale.
        $primarySummary = $primary ? $this->summarize($primary) : null;
        $duplicateSummary = $duplicate ? $this->summarize($duplicate) : null;

        return view('livewire.customers.merge', [
            'primaryResults' => $primaryResults,
            'duplicateResults' => $duplicateResults,
            'suggestions' => $suggestions,
            'primary' => $primary,
            'duplicate' => $duplicate,
            'primarySummary' => $primarySummary,
            'duplicateSummary' => $duplicateSummary,
        ])->layout('layouts.app');
    }

    /**
     * Side-by-side summary data for one customer.
     *
     * @return array{phone: string, name: string, sale_count: int, last_sale: string|null, online: bool}
     */
    protected function summarize(Customer $customer): array
    {
        $lastInvoice = $customer->saleInvoices()
            ->completed()
            ->orderByDesc('completed_at')
            ->first();

        return [
            'phone' => $customer->phone,
            'name' => $customer->name ?? __('N/A'),
            'sale_count' => $customer->saleInvoices()->completed()->count(),
            'last_sale' => $lastInvoice?->completed_at?->format('Y-m-d'),
            'online' => $customer->is_online_customer,
        ];
    }
}
