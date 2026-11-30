<?php

namespace App\Modules\Customers\Http\Livewire\Customers;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Identity\Models\User;
use Livewire\Component;

class CustomerView extends Component
{
    public Customer $customer;

    public function mount(Customer $customer, CustomerService $customerService): void
    {
        // A merged (inactive duplicate) customer redirects to the primary it
        // was merged into, with a banner (WF-25, Session 3.10).
        if ($customer->isMerged() && $customer->merged_into_id) {
            session()->flash('info', __(
                'This customer record was merged into :primary.',
                ['primary' => $customer->mergedInto?->display_name ?? '#'.$customer->merged_into_id],
            ));

            $this->redirect(route('customers.show', $customer->merged_into_id), navigate: true);

            return;
        }

        $this->authorize('view', $customer);

        /** @var User $viewer */
        $viewer = auth()->user();

        $this->customer = $customerService->get($customer, $viewer);
    }

    public function render(CustomerService $customerService)
    {
        /** @var User $viewer */
        $viewer = auth()->user();

        $history = $customerService->getPurchaseHistory($this->customer, $viewer);

        // Session 5.5 — the returns section (docs/19 §Session 5.5
        // deliverable 3): the customer's completed returns replace the
        // Phase 3 placeholder (the last @deferred(Phase 5) UI anchor).
        $returnHistory = $customerService->getReturnHistory($this->customer, $viewer);

        return view('livewire.customers.view', [
            'customer' => $this->customer,
            'history' => $history,
            'returnHistory' => $returnHistory,
        ])->layout('layouts.app');
    }
}
