<?php

use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Http\Livewire\POS\Checkout;
use App\Modules\Sales\Http\Livewire\POS\PointOfSale;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Every POS Livewire view has exactly ONE root element
|--------------------------------------------------------------------------
|
| Livewire attaches to the FIRST root and rewrites only that one on every
| update. The boutique checkout had a <style> beside the pane as a second
| root, so "click Collect and nothing happened" (owner report, 2026-12-29):
| the pane opened server-side (isOpen = true, the event had arrived) while
| the browser never redrew it. A view-level test asserts on the rendered
| STRING and cannot see this — only the structure can. Reproduced and proven
| fixed in a real browser against a real server; this pins it.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);
});

/**
 * The number of top-level ELEMENT nodes in a rendered component — comments,
 * whitespace and Livewire's echo markers do not count.
 */
function posViewRoots(string $html): int
{
    $html = preg_replace('/<!--\/?livewirefullecho.*?-->/s', '', $html) ?? $html;

    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument;
    $doc->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $body = $doc->getElementsByTagName('body')->item(0);
    $roots = 0;
    foreach ($body ? $body->childNodes : [] as $node) {
        if ($node->nodeType === XML_ELEMENT_NODE) {
            $roots++;
        }
    }

    return $roots;
}

describe('one root element', function () {
    it('the checkout pane — closed and open, in both layouts', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $garment = Garment::factory()->available()->atBranch($branch)->forProduct($product)->create();
        GarmentCurrentStock::where('garment_id', $garment->id)->update([
            'current_branch_id' => $branch->id,
            'current_status' => Garment::STATUS_AVAILABLE,
        ]);

        $payload = [
            'items' => [[
                'garment_id' => $garment->id,
                'barcode' => $garment->barcode,
                'serial' => $garment->fiscal_year_serial,
                'product_name' => $product->name,
                'size_label' => null,
                'standard_price' => '1000.00',
                'applied_discount' => '0.00',
                'final_price' => '1000.00',
                'minimum_price' => '900.00',
                'is_clearance' => false,
                'at_or_below_minimum' => false,
            ]],
            'saleType' => 'retail',
            'customerId' => null,
            'customerName' => null,
            'customerPhone' => null,
        ];

        foreach (['boutique', 'classic'] as $layout) {
            config(['nondon.pos.layout' => $layout]);

            $closed = Livewire::actingAs(salesperson($branch))->test(Checkout::class)->html();
            $open = Livewire::actingAs(salesperson($branch))
                ->test(Checkout::class)
                ->dispatch('openCheckout', $payload)
                ->assertSet('isOpen', true)
                ->html();

            expect(posViewRoots($closed))->toBe(1, "$layout checkout, closed")
                ->and(posViewRoots($open))->toBe(1, "$layout checkout, open")
                ->and($open)->toStartWith('<div');   // the pane itself is the root — not a <style>
        }
    });

    it('the POS screen, in both layouts', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $garment = Garment::factory()->available()->atBranch($branch)->forProduct($product)->create();
        GarmentCurrentStock::where('garment_id', $garment->id)->update([
            'current_branch_id' => $branch->id,
            'current_status' => Garment::STATUS_AVAILABLE,
        ]);

        foreach (['boutique', 'classic'] as $layout) {
            config(['nondon.pos.layout' => $layout]);

            $html = Livewire::actingAs(salesperson($branch))->test(PointOfSale::class)->html();

            expect(posViewRoots($html))->toBe(1, "$layout POS screen")
                ->and($html)->toStartWith('<div');
        }
    });
});
