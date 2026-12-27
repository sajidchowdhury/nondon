<?php

namespace App\Modules\Sales\Http\Livewire\Settings;

use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Services\PaymentMethodService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * PaymentMethodManager — the admin's POS payment-catalog screen (Session
 * 6.8 — docs/23 §3.7 decision 14; the CREATE path added in the post-Phase-7
 * setup-gap fix). ZERO business logic: the list with an inline edit form per
 * method PLUS the add-method form — every write goes through
 * PaymentMethodService (the immutable `name`, the unique key, the
 * last-cash-method guard, the forward-only cash semantics and the
 * `payment_method.create` / `payment_method.update` audits live there).
 * DEACTIVATE-ONLY removal: the screen never offers deletion — a deactivated
 * method stops appearing at the POS on the next load and stays resolvable
 * for history.
 */
class PaymentMethodManager extends Component
{
    /** @var array<int, array{display_name: string, requires_reference: bool, is_cash_method: bool, sort_order: string, is_active: bool}> keyed by the method id */
    public array $rows = [];

    public ?int $editingId = null;

    public string $successMessage = '';

    /** @var bool the add-method form is open */
    public bool $creating = false;

    /** @var array{name: string, display_name: string, requires_reference: bool, is_cash_method: bool, sort_order: string, is_active: bool} */
    public array $newMethod = [
        'name' => '',
        'display_name' => '',
        'requires_reference' => false,
        'is_cash_method' => false,
        'sort_order' => '0',
        'is_active' => true,
    ];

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

    public function startCreate(): void
    {
        $this->authorize('create', PaymentMethod::class);
        $this->creating = true;
        $this->successMessage = '';
        $this->resetErrorBag();
    }

    public function cancelCreate(): void
    {
        $this->creating = false;
        $this->resetNewMethod();
        $this->resetErrorBag();
    }

    public function create(): void
    {
        $this->authorize('create', PaymentMethod::class);
        $this->successMessage = '';
        $this->resetErrorBag();

        try {
            $created = app(PaymentMethodService::class)->create(auth()->user(), $this->newMethod);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError("newMethod.{$field}", $messages[0]);
            }

            return;
        }

        $this->creating = false;
        $this->resetNewMethod();
        $this->loadRows();
        $this->successMessage = __('Payment method :name added to the catalog.', ['name' => $created->display_name]);
    }

    /** The create form's pristine defaults (a new method is born active). */
    protected function resetNewMethod(): void
    {
        $this->newMethod = [
            'name' => '',
            'display_name' => '',
            'requires_reference' => false,
            'is_cash_method' => false,
            'sort_order' => '0',
            'is_active' => true,
        ];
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
