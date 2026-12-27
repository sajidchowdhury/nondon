<?php

/*

|--------------------------------------------------------------------------
| Session 6.8 — Payment-method admin (docs/23 §3.7 decision 14)
|--------------------------------------------------------------------------
|
| docs/23 §Session 6.8 deliverable 3 + the acceptance criteria:
|
|  - ROUTE: /settings/payment-methods is the admin's alone (system_settings.
|    manage semantics — PaymentMethodPolicy::manage); every other role 403.
|  - EDIT: display_name / requires_reference / is_cash_method / sort_order /
|    is_active save through PaymentMethodService; `name` is IMMUTABLE; the
|    audit `payment_method.update` carries BEFORE + AFTER of the changed
|    fields (and nothing when nothing changed).
|  - THE LAST-CASH-METHOD GUARD: deactivating the last active cash method —
|    or flipping its cash flag — is refused with the NAMED message; adding
|    another cash method first makes it possible.
|  - DEACTIVATE-ONLY: no delete path exists on the component or the service
|    and the view never offers deletion (structural).
|  - POS END-TO-END: a deactivated method vanishes from the POS — SaleService
|    refuses a sale paid with it ("not available") — and returns on
|    reactivation.
|
| Helpers are pmm-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Http\Livewire\Settings\PaymentMethodManager;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\PaymentMethodService;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->admin = adminUser();
    $this->b1 = Branch::where('code', 'B1')->first();
});

/*
|--------------------------------------------------------------------------
| The matrix
|--------------------------------------------------------------------------
*/

describe('the route is the admin\'s alone (system_settings.manage semantics)', function () {
    it('admin 200; every other role 403 — and the sidebar item shows for the admin only', function () {
        auth()->login($this->admin);
        $this->get(route('settings.payment-methods'))->assertStatus(200)->assertSee('Payment Methods');
        auth()->logout();

        foreach (['branch supervisor' => fn () => supervisor($this->b1), 'salesperson' => fn () => salesperson($this->b1), 'online supervisor' => fn () => onlineSupervisor(), 'online team' => fn () => onlineTeamMember()] as $role => $factory) {
            auth()->login($factory());
            $this->get(route('settings.payment-methods'))->assertForbidden("as {$role}");
            auth()->logout();
        }

        auth()->login(salesperson($this->b1));
        $this->get(route('cash.handovers.index'))->assertDontSee('Payment Methods');
        auth()->logout();
    });
});

/*
|--------------------------------------------------------------------------
| The edit flow
|--------------------------------------------------------------------------
*/

describe('the inline edit saves through the service', function () {
    it('edits display name, flags and sort order; the audit carries before/after of the changed fields only', function () {
        auth()->login($this->admin);

        $bkash = PaymentMethod::findByName('bkash');
        $sortBefore = (int) $bkash->sort_order;

        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $bkash->id)
            ->assertSet('editingId', $bkash->id)
            ->set('rows.'.$bkash->id.'.display_name', 'bKash (personal)')
            ->set('rows.'.$bkash->id.'.sort_order', '9')
            ->call('save', $bkash->id)
            ->assertSet('editingId', null)
            ->assertSet('successMessage', fn ($m) => str_contains($m, 'bKash (personal)'));

        $bkash->refresh();

        expect($bkash->display_name)->toBe('bKash (personal)')
            ->and($bkash->sort_order)->toBe(9)
            ->and($bkash->name)->toBe('bkash', 'the key is immutable')
            ->and($bkash->is_active)->toBeTrue();

        $audit = AuditLog::where('action', 'payment_method.update')->where('reference_id', $bkash->id)->firstOrFail();

        expect($audit->category)->toBe('catalog')
            ->and($audit->previous_values)->toEqual(['display_name' => 'bKash', 'sort_order' => (int) $sortBefore], 'only the fields that changed')
            ->and($audit->new_values)->toEqual(['display_name' => 'bKash (personal)', 'sort_order' => 9]);

        // A save that changes nothing writes no before/after payload.
        $before = AuditLog::where('action', 'payment_method.update')->count();

        Livewire::test(PaymentMethodManager::class)->call('edit', $bkash->id)->call('save', $bkash->id);

        expect(AuditLog::where('action', 'payment_method.update')->count())->toBe($before + 1)
            ->and(AuditLog::where('action', 'payment_method.update')->orderByDesc('id')->first()->new_values)->toBeNull('nothing changed — no values recorded');
    });

    it('refuses a blank display name and an out-of-range sort order by name', function () {
        auth()->login($this->admin);
        $bkash = PaymentMethod::findByName('bkash');

        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $bkash->id)
            ->set('rows.'.$bkash->id.'.display_name', '   ')
            ->call('save', $bkash->id)
            ->assertHasErrors(['rows.'.$bkash->id.'.display_name'])
            ->assertSet('editingId', $bkash->id, 'stays in edit mode');

        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $bkash->id)
            ->set('rows.'.$bkash->id.'.sort_order', '70000')
            ->call('save', $bkash->id)
            ->assertHasErrors(['rows.'.$bkash->id.'.sort_order']);

        expect($bkash->fresh()->display_name)->toBe('bKash');
    });
});

/*
|--------------------------------------------------------------------------
| The last-cash-method guard
|--------------------------------------------------------------------------
*/

describe('the last-cash-method guard — a POS with no way to record cash cannot work', function () {
    it('refuses deactivating the last active cash method by name; adding another cash method first makes it possible', function () {
        auth()->login($this->admin);
        $cash = PaymentMethod::findByName('cash');

        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $cash->id)
            ->set('rows.'.$cash->id.'.is_active', false)
            ->call('save', $cash->id)
            ->assertHasErrors(['rows.'.$cash->id.'.is_active']);

        expect($cash->fresh()->is_active)->toBeTrue('still active — the guard refused');

        // Flipping the cash flag off the last cash method has the same effect.
        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $cash->id)
            ->set('rows.'.$cash->id.'.is_cash_method', false)
            ->call('save', $cash->id)
            ->assertHasErrors(['rows.'.$cash->id.'.is_cash_method']);

        expect($cash->fresh()->is_cash_method)->toBeTrue();

        // A second cash method exists now → the first may go.
        $other = PaymentMethod::factory()->create(['name' => 'cash_drawer_2', 'display_name' => 'Second Drawer', 'is_cash_method' => true, 'requires_reference' => false]);

        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $cash->id)
            ->set('rows.'.$cash->id.'.is_active', false)
            ->call('save', $cash->id)
            ->assertHasNoErrors();

        expect($cash->fresh()->is_active)->toBeFalse()
            ->and($other->fresh()->is_active)->toBeTrue();
    });

    it('the service itself refuses — the named message', function () {
        $cash = PaymentMethod::findByName('cash');

        try {
            app(PaymentMethodService::class)->update($cash, $this->admin, ['is_active' => false]);
            $this->fail('the last-cash-method guard must refuse');
        } catch (ValidationException $e) {
            expect($e->errors()['is_active'][0])->toContain('last active cash method')
                ->toContain('Cash');
        }
    });
});

/*
|--------------------------------------------------------------------------
| Deactivate-only + POS end-to-end
|--------------------------------------------------------------------------
*/

describe('deactivate-only, and the POS reads the same catalog', function () {
    it('no delete path exists (component, service, view) — a deactivated method stays resolvable', function () {
        foreach ([PaymentMethodManager::class, PaymentMethodService::class] as $class) {
            $methods = collect((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC))->map(fn ($m) => $m->name)->all();

            expect($methods)->not->toContain('delete')->not->toContain('destroy')->not->toContain('remove');
        }

        $view = file_get_contents(resource_path('views/livewire/sales/settings/payment-methods.blade.php'));

        expect($view)->not->toContain('Delete')->not->toContain('wire:click="delete');

        auth()->login($this->admin);
        $bkash = PaymentMethod::findByName('bkash');

        Livewire::test(PaymentMethodManager::class)->call('edit', $bkash->id)->set('rows.'.$bkash->id.'.is_active', false)->call('save', $bkash->id)->assertHasNoErrors();

        expect(PaymentMethod::findByName('bkash'))->not->toBeNull('deactivated, never deleted');
    });

    it('POS END-TO-END: a deactivated method vanishes from the POS (SaleService refuses it by name) and returns on reactivation', function () {
        $seller = salesperson($this->b1);
        auth()->login($seller);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);

        app(PaymentMethodService::class)->update(PaymentMethod::findByName('bkash'), $this->admin, ['is_active' => false]);

        try {
            app(SaleService::class)->complete($seller, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $garment->id]],
                'payments' => [['method' => 'bkash', 'amount' => 1000, 'reference' => 'TRX-1']],
            ]);
            $this->fail('a deactivated method must be refused by the POS');
        } catch (ValidationException $e) {
            expect($e->errors()['payments'][0])->toContain('bkash is not available');
        }

        expect(SaleInvoice::count())->toBe(0);

        app(PaymentMethodService::class)->update(PaymentMethod::findByName('bkash'), $this->admin, ['is_active' => true]);

        $invoice = app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->fresh()->id]],
            'payments' => [['method' => 'bkash', 'amount' => 1000, 'reference' => 'TRX-2']],
        ]);

        expect($invoice->status)->toBe('completed');
    });
});

/*
|--------------------------------------------------------------------------
| The create path — setting up a NEW method (the setup-gap fix)
|--------------------------------------------------------------------------
*/

describe('the create path — setting up a NEW method', function () {
    it('the admin adds a method; it lands in the catalog, the audit AND the POS', function () {
        auth()->login($this->admin);

        Livewire::test(PaymentMethodManager::class)
            ->call('startCreate')
            ->assertSet('creating', true)
            ->set('newMethod.name', 'rocket')
            ->set('newMethod.display_name', 'Rocket')
            ->set('newMethod.requires_reference', true)
            ->set('newMethod.sort_order', '40')
            ->call('create')
            ->assertSet('creating', false)
            ->assertSet('successMessage', fn ($m) => str_contains($m, 'Rocket'));

        $method = PaymentMethod::findByName('rocket');

        expect($method->display_name)->toBe('Rocket')
            ->and($method->requires_reference)->toBeTrue()
            ->and($method->is_cash_method)->toBeFalse()
            ->and($method->is_active)->toBeTrue('a new method is born active')
            ->and($method->sort_order)->toBe(40);

        $audit = AuditLog::where('action', 'payment_method.create')->where('reference_id', $method->id)->firstOrFail();

        expect($audit->category)->toBe('catalog')
            ->and($audit->previous_values)->toBeNull('nothing precedes a creation')
            ->and($audit->new_values['name'])->toBe('rocket')
            ->and($audit->new_values['display_name'])->toBe('Rocket')
            ->and($audit->new_values['is_active'])->toBeTrue();

        // The POS reads the same catalog: the fresh method is sale-ready immediately.
        $seller = salesperson($this->b1);
        auth()->logout();
        auth()->login($seller);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);

        $invoice = app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'rocket', 'amount' => 1000, 'reference' => 'TRX-R1']],
        ]);

        expect($invoice->status)->toBe('completed', 'the freshly created method accepted a real sale');
    });

    it('refuses a duplicate key, a malformed key and a blank display name — by name', function () {
        auth()->login($this->admin);

        Livewire::test(PaymentMethodManager::class)
            ->call('startCreate')
            ->set('newMethod.name', 'bkash')
            ->set('newMethod.display_name', 'Another bKash')
            ->call('create')
            ->assertHasErrors(['newMethod.name'])
            ->assertSet('creating', true, 'stays in create mode');

        expect(PaymentMethod::findByName('bkash')->display_name)->toBe('bKash', 'the existing method is untouched');

        foreach (['Rocket Pay', '9pay', ''] as $badKey) {
            Livewire::test(PaymentMethodManager::class)
                ->call('startCreate')
                ->set('newMethod.name', $badKey)
                ->set('newMethod.display_name', 'Whatever')
                ->call('create')
                ->assertHasErrors(['newMethod.name']);
        }

        Livewire::test(PaymentMethodManager::class)
            ->call('startCreate')
            ->set('newMethod.name', 'okpay')
            ->set('newMethod.display_name', '   ')
            ->call('create')
            ->assertHasErrors(['newMethod.display_name']);

        expect(PaymentMethod::query()->where('name', 'okpay')->exists())->toBeFalse();
    });

    it('is the admin alone — every other role is refused by the service, by name', function () {
        foreach (['branch supervisor' => fn () => supervisor($this->b1), 'salesperson' => fn () => salesperson($this->b1), 'online supervisor' => fn () => onlineSupervisor(), 'online team' => fn () => onlineTeamMember()] as $role => $factory) {
            $actor = $factory();
            auth()->login($actor);

            try {
                app(PaymentMethodService::class)->create($actor, ['name' => 'x_pay', 'display_name' => 'X Pay']);
                $this->fail("{$role} must not create payment methods");
            } catch (ValidationException $e) {
                expect($e->errors()['payment_method'][0])->toContain('Main Branch Admin');
            }

            auth()->logout();
        }

        expect(PaymentMethod::query()->where('name', 'x_pay')->exists())->toBeFalse();
    });

    it('a second cash method created through the screen unlocks deactivating the old last cash method', function () {
        auth()->login($this->admin);
        $cash = PaymentMethod::findByName('cash');

        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $cash->id)
            ->set('rows.'.$cash->id.'.is_active', false)
            ->call('save', $cash->id)
            ->assertHasErrors(['rows.'.$cash->id.'.is_active']);

        expect($cash->fresh()->is_active)->toBeTrue('still the last cash method');

        Livewire::test(PaymentMethodManager::class)
            ->call('startCreate')
            ->set('newMethod.name', 'cash_counter_2')
            ->set('newMethod.display_name', 'Second Counter Drawer')
            ->set('newMethod.is_cash_method', true)
            ->call('create')
            ->assertHasNoErrors();

        // The guard is satisfied now — the original cash method may go.
        Livewire::test(PaymentMethodManager::class)
            ->call('edit', $cash->id)
            ->set('rows.'.$cash->id.'.is_active', false)
            ->call('save', $cash->id)
            ->assertHasNoErrors();

        expect($cash->fresh()->is_active)->toBeFalse()
            ->and(PaymentMethod::findByName('cash_counter_2')->is_active)->toBeTrue();
    });
});
