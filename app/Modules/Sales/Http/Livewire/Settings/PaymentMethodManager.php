<?php

namespace App\Modules\Sales\Http\Livewire\Settings;

use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Services\PaymentMethodService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * PaymentMethodManager — the admin's POS payment-catalog screen (Session
 * 6.8 — docs/23 §3.7 decision 14). ZERO business logic: the list with an
 * inline edit form per method; every save goes through
 * PaymentMethodService::update() (the immutable `name`, the last-cash-method
 * guard, the forward-only cash semantics and the `payment_method.update`
 * audit live there). DEACTIVATE-ONLY: the screen never offers deletion —
 * a deactivated method stops appearing at the POS on the next load and
 * stays resolvable for history.
 */
class PaymentMethodManager extends Component
{
    /** @var array<int, array{display_name: string, requires_reference: bool, is_cash_method: bool, sort_order: string, is_active: bool}> keyed by the method id */
    public array $rows = [];

    public ?int $editingId = null;

    public string $successMessage = '';

    public function mount(): void
    {
        $this->authorize('manage', PaymentMethod::class);
        $this->loadRows();
    }

    /** The rows keyed by method id (the same order the list renders). */
    public function loadRows(): void
    {
        $this->rows = PaymentMethod::query()->orderBy('sort_order')->orderBy('id')->get()->mapWithKeys(fn (PaymentMethod $m) => [
            (int) $m->id => [
                'display_name' => (string) $m->display_name,
                'requires_reference' => (bool) $m->requires_reference,
                'is_cash_method' => (bool) $m->is_cash_method,
                'sort_order' => (string) $m->sort_order,
                'is_active' => (bool) $m->is_active,
            ],
        ])->all();
    }

    public function edit(int $id): void
    {
        $this->authorize('update', PaymentMethod::findOrFail($id));
        $this->editingId = $id;
        $this->successMessage = '';
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->editingId = null;
        $this->loadRows();
        $this->resetErrorBag();
    }

    public function save(int $id): void
    {
        $this->authorize('update', PaymentMethod::findOrFail($id));
        $this->successMessage = '';
        $this->resetErrorBag();

        try {
            $updated = app(PaymentMethodService::class)->update(PaymentMethod::findOrFail($id), auth()->user(), $this->rows[$id] ?? []);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError("rows.{$id}.{$field}", $messages[0]);
            }

            return;
        }

        $this->editingId = null;
        $this->loadRows();
        $this->successMessage = __('Payment method :name saved.', ['name' => $updated->display_name]);
    }

    public function render()
    {
        $this->authorize('manage', PaymentMethod::class);

        return view('livewire.sales.settings.payment-methods', [
            'methods' => PaymentMethod::query()->orderBy('sort_order')->orderBy('id')->get(),
            'activeCashCount' => PaymentMethod::query()->where('is_cash_method', true)->where('is_active', true)->count(),
        ])->layout('layouts.app');
    }
}
