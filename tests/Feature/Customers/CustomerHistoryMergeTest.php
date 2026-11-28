<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Http\Livewire\Customers\CustomerMerge;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Fixtures
|--------------------------------------------------------------------------
*/

/**
 * Create a completed sale for the given customer (1 item, cash).
 */
function completeSaleFor(Customer $customer, Branch $branch, float $amount = 1000): SaleInvoice
{
    $salesperson = salesperson($branch);
    auth()->login($salesperson);

    [$product] = productWithPrice($amount, $amount / 2);
    $garment = availableGarmentAtBranch($branch, $product);

    return app(SaleService::class)->complete($salesperson, $branch, [
        'customer_id' => $customer->id,
        'sale_type' => 'retail',
        'items' => [['garment_id' => $garment->id]],
        'payments' => [['method' => 'cash', 'amount' => $amount]],
    ]);
}

/*
|--------------------------------------------------------------------------
| Purchase history
|--------------------------------------------------------------------------
*/

describe('purchase history', function () {
    it('returns completed sales with items and payments', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();
        $customer = Customer::factory()->create(['phone' => '01711000001', 'name' => 'History Buyer']);

        completeSaleFor($customer, $branch, 1200);

        $history = app(CustomerService::class)->getPurchaseHistory($customer, $admin);

        expect($history)->toHaveCount(1);

        $invoice = $history->first();
        expect($invoice->invoice_number)->not->toBeNull()
            ->and($invoice->status)->toBe(SaleInvoice::STATUS_COMPLETED)
            ->and($invoice->relationLoaded('items'))->toBeTrue()
            ->and($invoice->relationLoaded('payments'))->toBeTrue()
            ->and($invoice->items->count())->toBe(1)
            ->and($invoice->payments->pluck('payment_method'))->toContain('cash')
            ->and($invoice->branch?->code)->toBe('B1')
            ->and($invoice->salesperson)->not->toBeNull();
    });

    it('orders history newest first', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();
        $customer = Customer::factory()->create(['phone' => '01711000002']);

        $first = completeSaleFor($customer, $branch, 1000);
        usleep(20000); // ensure distinct completed_at
        $second = completeSaleFor($customer, $branch, 1500);

        SaleInvoice::where('id', $first->id)->update(['completed_at' => now()->subDays(2)]);
        SaleInvoice::where('id', $second->id)->update(['completed_at' => now()->subDay()]);

        $history = app(CustomerService::class)->getPurchaseHistory($customer, $admin);

        expect($history->count())->toBe(2)
            ->and($history->first()->id)->toBe($second->id)
            ->and($history->last()->id)->toBe($first->id);
    });

    it('excludes draft invoices (completed sales only)', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();
        $customer = Customer::factory()->create(['phone' => '01711000003']);

        completeSaleFor($customer, $branch, 1000);

        // A draft invoice must not appear in the history.
        SaleInvoice::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'status' => SaleInvoice::STATUS_DRAFT,
        ]);

        $history = app(CustomerService::class)->getPurchaseHistory($customer, $admin);

        expect($history)->toHaveCount(1)
            ->and($history->every(fn ($i) => $i->status === SaleInvoice::STATUS_COMPLETED))->toBeTrue();
    });

    it('enforces PII scope — salesperson cannot view an online customer history', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $sp = salesperson($b1);
        $this->actingAs($sp);

        $onlineCustomer = Customer::factory()->online()->create(['phone' => '01711000004', 'name' => 'Online Only']);

        $service = app(CustomerService::class);

        expect(fn () => $service->getPurchaseHistory($onlineCustomer, $sp))
            ->toThrow(AuthorizationException::class);
    });

    it('allows branch staff to view a walk-in customer history on any date (ADR-018)', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $sup = supervisor($b1);
        $this->actingAs($sup);

        $customer = Customer::factory()->walkIn()->create(['phone' => '01711000005']);
        completeSaleFor($customer, $b1, 900);

        // Backdate the sale 3 days — single-customer lookup is allowed any date.
        SaleInvoice::where('customer_id', $customer->id)->update(['completed_at' => now()->subDays(3)]);

        $history = app(CustomerService::class)->getPurchaseHistory($customer, $sup);

        expect($history)->toHaveCount(1);
    });

    it('renders an empty history gracefully', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $customer = Customer::factory()->walkIn()->create(['phone' => '01711000006']);

        $response = $this->get(route('customers.show', $customer));

        $response->assertOk();
        $response->assertSee('No completed purchases');
    });

    it('renders the full history table on the customer page', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $branch = Branch::where('code', 'B1')->first();
        $customer = Customer::factory()->walkIn()->create(['phone' => '01711000007', 'name' => 'Table Buyer']);

        $invoice = completeSaleFor($customer, $branch, 1100);

        $response = $this->get(route('customers.show', $customer));

        $response->assertOk();
        $response->assertSee($invoice->invoice_number);
        $response->assertSee('B1');
    });
});

/*
|--------------------------------------------------------------------------
| Duplicate merge (WF-25)
|--------------------------------------------------------------------------
*/

describe('duplicate merge', function () {
    it('admin merges duplicate into primary — invoices re-linked, duplicate inactive, audit written', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000001', 'name' => 'Real Person']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000099', 'name' => 'Real Person Dup']);

        $invoice = completeSaleFor($duplicate, $branch, 1000);

        $result = app(CustomerService::class)->merge($primary, $duplicate, $admin);

        expect($result->id)->toBe($primary->id)
            ->and($invoice->fresh()->customer_id)->toBe($primary->id)
            ->and($duplicate->fresh()->is_active)->toBeFalse()
            ->and($duplicate->fresh()->merged_into_id)->toBe($primary->id)
            ->and($primary->fresh()->is_active)->toBeTrue();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'customer.merge',
            'reference_type' => 'customer',
            'reference_id' => $primary->id,
        ]);
    });

    it('the customer.merge audit payload records the moved invoice ids, the duplicate and the primary (3.12.5)', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000010', 'name' => 'Payload Primary']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000090', 'name' => 'Payload Dup']);

        $movedA = completeSaleFor($duplicate, $branch, 1000);
        $movedB = completeSaleFor($duplicate, $branch, 500);
        $primarysOwn = completeSaleFor($primary, $branch, 300); // already the primary's — never listed as moved

        app(CustomerService::class)->merge($primary, $duplicate, $admin);

        $audit = AuditLog::where('action', 'customer.merge')
            ->where('reference_type', 'customer')
            ->where('reference_id', $primary->id)
            ->latest('id')->first();

        expect($audit)->not->toBeNull()
            ->and($audit->user_id)->toBe($admin->id)
            ->and($audit->category)->toBe('customers');

        $previous = $audit->previous_values;
        $new = $audit->new_values;

        // previous_values: which duplicate, its phone, exactly which invoices moved.
        expect($previous['duplicate_id'])->toBe($duplicate->id)
            ->and($previous['duplicate_phone'])->toBe($duplicate->phone)
            ->and($previous['moved_invoice_ids'])->toBe([$movedA->id, $movedB->id])
            ->and($previous['moved_invoice_count'])->toBe(2)
            ->and($previous['moved_invoice_ids'])->not->toContain($primarysOwn->id);

        // new_values: the merge target and the duplicate's inactive state.
        expect($new['primary_id'])->toBe($primary->id)
            ->and($new['primary_phone'])->toBe($primary->phone)
            ->and($new['duplicate_is_active'])->toBeFalse()
            ->and($new['duplicate_merged_into_id'])->toBe($primary->id);
    });

    it('after merge the duplicate sales appear under the primary history', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000002']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000098']);

        $saleOnDuplicate = completeSaleFor($duplicate, $branch, 1300);
        $saleOnPrimary = completeSaleFor($primary, $branch, 700);

        app(CustomerService::class)->merge($primary, $duplicate, $admin);

        $history = app(CustomerService::class)->getPurchaseHistory($primary, $admin);

        expect($history->count())->toBe(2)
            ->and($history->pluck('id'))->toContain($saleOnDuplicate->id)
            ->and($history->pluck('id'))->toContain($saleOnPrimary->id);

        // The duplicate's own history is now empty.
        expect(app(CustomerService::class)->getPurchaseHistory($duplicate->fresh(), $admin))->toBeEmpty();
    });

    it('merged duplicate resolves to the primary in POS lookup (findOrCreateByPhone)', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();
        $sp = salesperson($branch);
        $this->actingAs($sp);

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000003', 'name' => 'POS Primary']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000097']);

        app(CustomerService::class)->merge($primary, $duplicate, $admin);

        $resolved = app(CustomerService::class)->findOrCreateByPhone('01712000097', $sp);

        expect($resolved->id)->toBe($primary->id)
            ->and($resolved->phone)->toBe($primary->phone);
    });

    it('refuses merging a customer into itself', function () {
        $admin = adminUser();
        $customer = Customer::factory()->create(['phone' => '01712000004']);

        expect(fn () => app(CustomerService::class)->merge($customer, $customer, $admin))
            ->toThrow(ValidationException::class);
    });

    it('refuses merging an already-merged duplicate', function () {
        $admin = adminUser();
        $primary = Customer::factory()->create(['phone' => '01712000005']);
        $duplicate = Customer::factory()->create(['phone' => '01712000096']);
        $third = Customer::factory()->create(['phone' => '01712000095']);

        app(CustomerService::class)->merge($primary, $duplicate, $admin);

        expect(fn () => app(CustomerService::class)->merge($third, $duplicate, $admin))
            ->toThrow(ValidationException::class);
    });

    it('non-admin cannot merge (403 from policy, exception from service)', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $sp = salesperson($b1);
        $this->actingAs($sp);

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000006']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000094']);

        expect(fn () => app(CustomerService::class)->merge($primary, $duplicate, $sp))
            ->toThrow(AuthorizationException::class);
    });
});

/*
|--------------------------------------------------------------------------
| Merge UI
|--------------------------------------------------------------------------
*/

describe('merge UI', function () {
    it('merge page loads for admin', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $this->get(route('customers.merge'))
            ->assertOk()
            ->assertSee('Merge Duplicate Customers');
    });

    it('merge page is admin-only (403 for salesperson)', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $this->actingAs(salesperson($b1));

        $this->get(route('customers.merge'))->assertForbidden();
    });

    it('suggested duplicates appear for admin matching pairs', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        // Same name, same 5-digit prefix → flagged.
        Customer::factory()->walkIn()->create(['phone' => '01713000001', 'name' => 'Fatema Akter']);
        Customer::factory()->walkIn()->create(['phone' => '01713000042', 'name' => 'Fatema Akter']);

        // Same name, different prefix → NOT flagged.
        Customer::factory()->walkIn()->create(['phone' => '01883000001', 'name' => 'Rahim Uddin']);
        Customer::factory()->walkIn()->create(['phone' => '01913000007', 'name' => 'Rahim Uddin']);

        $response = $this->get(route('customers.merge'));

        $response->assertOk();
        $response->assertSee('Suggested duplicates');
        $response->assertSee('01713000001');
        $response->assertSee('01713000042');
        $response->assertDontSee('01883000001');
    });

    it('duplicate suggestions are not shown to non-admin', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $sup = supervisor($b1);
        $this->actingAs($sup);

        Customer::factory()->walkIn()->create(['phone' => '01713000003', 'name' => 'Nusrat Jahan']);
        Customer::factory()->walkIn()->create(['phone' => '01713000044', 'name' => 'Nusrat Jahan']);

        // Suggestions array is empty for non-admin even though matches exist.
        expect(app(CustomerService::class)->getPossibleDuplicates($sup))->toBeArray()->toBeEmpty();

        $response = $this->get(route('customers.index'));
        $response->assertOk();
        $response->assertDontSee('Possible duplicates');
    });

    it('merged duplicate view redirects to the primary with a banner', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000007', 'name' => 'Redirect Target']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000093']);

        app(CustomerService::class)->merge($primary, $duplicate, $admin);

        $response = $this->get(route('customers.show', $duplicate->fresh()));

        $response->assertRedirect(route('customers.show', $primary));
    });

    it('merge flow via Livewire: select, confirm, redirect to primary', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $primary = Customer::factory()->walkIn()->create(['phone' => '01712000008', 'name' => 'Livewire Primary']);
        $duplicate = Customer::factory()->walkIn()->create(['phone' => '01712000092']);

        Livewire::test(CustomerMerge::class)
            ->call('selectPrimary', $primary->id)
            ->assertSet('primaryId', $primary->id)
            ->call('selectDuplicate', $duplicate->id)
            ->assertSet('duplicateId', $duplicate->id)
            ->call('confirmMerge')
            ->assertRedirect(route('customers.show', $primary));

        expect($duplicate->fresh()->is_active)->toBeFalse()
            ->and($duplicate->fresh()->merged_into_id)->toBe($primary->id);
    });
});
