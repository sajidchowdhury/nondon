<?php

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Models\PaymentMethod;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PaymentMethodService — the admin's management of the POS payment catalog
 * (Session 6.8 — docs/23 §Session 6.8 deliverable 3, §3.7 decision 14).
 *
 * The catalog is CONFIGURATION the POS reads (SaleService validates every
 * sale's methods against it); managing it is not a cash movement, so no
 * token beyond the admin-only `system_settings.manage` exists (decision 14 /
 * §3.6 — no token sprawl).
 *
 * THE RULES:
 *
 *  - EDITABLE: display_name, requires_reference, is_cash_method, sort_order,
 *    is_active. `name` is IMMUTABLE — `sale_payments.payment_method`
 *    references it by string; a renamed method would orphan history.
 *  - DEACTIVATE-ONLY: there is no delete path. A method referenced by
 *    historical sale_payments stays resolvable forever (the soft-deactivation
 *    precedent); the UI never offers deletion (asserted).
 *  - THE LAST-CASH-METHOD GUARD: a POS with no way to record cash is a
 *    broken POS. A method cannot be deactivated — or lose its cash flag —
 *    while it is the LAST active cash method and at least one physical
 *    branch is active. The guard is a validation rule with a NAMED message.
 *  - FORWARD-ONLY CASH SEMANTICS (decision 14): `is_cash_method` is read
 *    by the 6.3 collection listener at sale time, so a flag change never
 *    re-derives history — the ledger written at sale time IS the history.
 *  - CREATE (the setup path the 6.8 screen shipped without): the admin adds
 *    a NEW method — the immutable machine `name` is required here (lowercase
 *    letters, digits, underscores, ≤ 50, UNIQUE — the pre-check names the
 *    refusal and the SQLSTATE 23505 catch converts a lost race into the
 *    SAME named refusal); NO last-cash-method guard BY DESIGN (a creation
 *    can only ADD cash capability, never remove it — the guard lives in
 *    update(), where capability can be lost); a new method is born ACTIVE
 *    unless said otherwise; the `payment_method.create` audit carries the
 *    full AFTER payload and NO BEFORE, inside the transaction.
 *  - AUDIT: every update writes `payment_method.update` with the BEFORE and
 *    AFTER values of the fields that changed (category `catalog` via the
 *    existing prefix map), inside the transaction.
 */
class PaymentMethodService
{
    /** The fields the admin may edit — `name` is deliberately absent. */
    public const EDITABLE = ['display_name', 'requires_reference', 'is_cash_method', 'sort_order', 'is_active'];

    /**
     * Create a NEW catalog entry — the setup path (see the class rules: the
     * unique immutable key, no last-cash guard BY DESIGN, born active,
     * the `payment_method.create` audit with no BEFORE payload).
     *
     * @param  array<string, mixed>  $fields
     */
    public function create(User $admin, array $fields): PaymentMethod
    {
        if (! $admin->can('create', PaymentMethod::class)) {
            throw ValidationException::withMessages([
                'payment_method' => __('Only the Main Branch Admin can manage payment methods.'),
            ]);
        }

        $name = strtolower(trim((string) ($fields['name'] ?? '')));

        if ($name === '' || mb_strlen($name) > 50 || ! preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            throw ValidationException::withMessages([
                'name' => __('The method key is required — up to 50 characters: lowercase letters, digits and underscores, starting with a letter. It is permanent (e.g. rocket).'),
            ]);
        }

        if (PaymentMethod::query()->where('name', $name)->exists()) {
            throw ValidationException::withMessages([
                'name' => __('A payment method with the key ":name" already exists — deactivate or edit it instead.', ['name' => $name]),
            ]);
        }

        $display = trim((string) ($fields['display_name'] ?? ''));

        if ($display === '' || mb_strlen($display) > 100) {
            throw ValidationException::withMessages([
                'display_name' => __('The display name is required (up to 100 characters).'),
            ]);
        }

        $sortOrder = $fields['sort_order'] ?? 0;

        if (! is_numeric($sortOrder) || (int) $sortOrder < 0 || (int) $sortOrder > 65535) {
            throw ValidationException::withMessages([
                'sort_order' => __('The sort order must be a whole number between 0 and 65,535.'),
            ]);
        }

        $next = [
            'name' => $name,
            'display_name' => $display,
            'requires_reference' => (bool) ($fields['requires_reference'] ?? false),
            'is_cash_method' => (bool) ($fields['is_cash_method'] ?? false),
            'sort_order' => (int) $sortOrder,
            'is_active' => (bool) ($fields['is_active'] ?? true),
        ];

        try {
            return DB::transaction(function () use ($next, $admin) {
                $created = PaymentMethod::query()->create($next); // the UNIQUE index on name closes the check-then-insert race

                event(new AuditableEvent('payment_method.create', [
                    'category' => 'catalog',
                    'reference_type' => 'payment_method',
                    'reference_id' => $created->id,
                    'previous_values' => null, // nothing precedes a creation
                    'new_values' => $next,
                    'reason' => __('Payment method :name added by :admin', ['name' => $created->name, 'admin' => $admin->full_name ?? $admin->username]),
                    'user_id' => $admin->id,
                ]));

                return $created;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') { // a lost UNIQUE race — the same named refusal as the pre-check
                throw ValidationException::withMessages([
                    'name' => __('A payment method with the key ":name" already exists — deactivate or edit it instead.', ['name' => $next['name']]),
                ]);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $fields  the editable fields (anything else is ignored)
     */
    public function update(PaymentMethod $method, User $admin, array $fields): PaymentMethod
    {
        if (! $admin->can('update', $method)) {
            throw ValidationException::withMessages([
                'payment_method' => __('Only the Main Branch Admin can manage payment methods.'),
            ]);
        }

        $display = trim((string) ($fields['display_name'] ?? $method->display_name));

        if ($display === '' || mb_strlen($display) > 100) {
            throw ValidationException::withMessages([
                'display_name' => __('The display name is required (up to 100 characters).'),
            ]);
        }

        $sortOrder = $fields['sort_order'] ?? $method->sort_order;

        if (! is_numeric($sortOrder) || (int) $sortOrder < 0 || (int) $sortOrder > 65535) {
            throw ValidationException::withMessages([
                'sort_order' => __('The sort order must be a whole number between 0 and 65,535.'),
            ]);
        }

        $next = [
            'display_name' => $display,
            'requires_reference' => (bool) ($fields['requires_reference'] ?? $method->requires_reference),
            'is_cash_method' => (bool) ($fields['is_cash_method'] ?? $method->is_cash_method),
            'sort_order' => (int) $sortOrder,
            'is_active' => (bool) ($fields['is_active'] ?? $method->is_active),
        ];

        $losingCash = $method->is_cash_method && (! $next['is_cash_method'] || ! $next['is_active']);

        if ($losingCash && $this->isLastActiveCashMethod($method) && $this->physicalBranchesActive()) {
            // The refusal names the field the admin changed: deactivating the
            // last cash method (is_active) or stripping its cash flag
            // (is_cash_method) — both leave the POS with no way to record cash.
            throw ValidationException::withMessages([
                $next['is_active'] ? 'is_cash_method' : 'is_active' => __(':name is the last active cash method — a POS with no way to record cash cannot work. Activate another cash method first.', ['name' => $method->display_name]),
            ]);
        }

        return DB::transaction(function () use ($method, $admin, $next) {
            $locked = PaymentMethod::query()->whereKey($method->id)->lockForUpdate()->firstOrFail();

            $before = $locked->only(self::EDITABLE);
            $after = array_intersect_key($next, $before);
            $changed = array_filter($after, fn ($value, $key) => (string) $value !== (string) $before[$key], ARRAY_FILTER_USE_BOTH);

            if ($changed !== []) {
                $locked->update($after);
            }

            event(new AuditableEvent('payment_method.update', [
                'category' => 'catalog',
                'reference_type' => 'payment_method',
                'reference_id' => $locked->id,
                'previous_values' => $changed === [] ? null : array_intersect_key($before, $changed),
                'new_values' => $changed === [] ? null : $changed,
                'reason' => __('Payment method :name updated by :admin', ['name' => $locked->name, 'admin' => $admin->full_name ?? $admin->username]),
                'user_id' => $admin->id,
            ]));

            return $locked->fresh();
        });
    }

    protected function isLastActiveCashMethod(PaymentMethod $method): bool
    {
        return PaymentMethod::query()
            ->where('is_cash_method', true)
            ->where('is_active', true)
            ->whereKeyNot($method->id)
            ->doesntExist();
    }

    protected function physicalBranchesActive(): bool
    {
        return Branch::query()->where('is_online_channel', false)->where('is_active', true)->exists();
    }
}
