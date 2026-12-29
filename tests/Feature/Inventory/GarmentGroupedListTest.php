<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Http\Livewire\Garments\GarmentList;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\View\Compilers\BladeCompiler;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| GarmentGroupedListTest — the grouped garments list (owner request 2026-12-29)
|--------------------------------------------------------------------------
| The list shows one row per product × branch × status with the size list and
| the piece count ("DD · 34, 36 · B1 · Available · 3 pcs"); clicking a row opens
| that group's pieces in a modal. The per-piece table stays as the PIECES view.
|
|  - the grouping is a COUNT(*) over the SAME filtered query the per-piece view
|    runs, so the two views cannot disagree — pinned here filter by filter;
|  - the modal re-runs that query narrowed to one group: nothing from the client
|    is trusted except the group key, which the page already showed (same
|    `viewAny` gate — no new route, no new token);
|  - the structural guard is the StockCountUiTest pattern over the two views.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->product = Product::factory()->create(['code' => 'DD', 'name' => 'DD']);
    $this->size34 = ProductSize::factory()->forProduct($this->product)->create(['size_label' => '34']);
    $this->size36 = ProductSize::factory()->forProduct($this->product)->create(['size_label' => '36']);
    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
});

/** A garment of $product in $size at $branch with $status (the factory keeps the projection in step). */
function groupedListPiece(Product $product, ?ProductSize $size, Branch $branch, string $status = Garment::STATUS_AVAILABLE): Garment
{
    return Garment::factory()->create([
        'product_id' => $product->id,
        'product_size_id' => $size?->id,
        'current_branch_id' => $branch->id,
        'current_status' => $status,
    ]);
}

describe('grouped garments list', function () {
    it('shows one row per product × branch × status with the sizes and the piece count', function () {
        groupedListPiece($this->product, $this->size34, $this->b1);
        groupedListPiece($this->product, $this->size34, $this->b1);
        groupedListPiece($this->product, $this->size36, $this->b1);

        Livewire::actingAs(adminUser())
            ->test(GarmentList::class)
            ->assertOk()
            ->assertSet('viewMode', 'grouped')
            ->assertSeeText('DD')
            ->assertSeeText('34, 36')
            ->assertSeeTextInOrder(['DD', 'B1', 'Available', '3 pcs']);
    });

    it('keeps branches and statuses in separate rows', function () {
        groupedListPiece($this->product, $this->size34, $this->b1);
        groupedListPiece($this->product, $this->size34, $this->b1);
        groupedListPiece($this->product, $this->size36, $this->b2);
        groupedListPiece($this->product, $this->size34, $this->b1, Garment::STATUS_RESERVED);

        Livewire::actingAs(adminUser())
            ->test(GarmentList::class)
            ->assertSeeText('2 pcs')
            ->assertSeeText('1 pc')
            ->assertSeeText('Reserved')
            ->assertSeeText('B2');
    });

    it('applies every filter to the groups — the same query the pieces view runs', function () {
        groupedListPiece($this->product, $this->size34, $this->b1);
        groupedListPiece($this->product, $this->size34, $this->b2);
        $atB2 = groupedListPiece($this->product, $this->size36, $this->b2);
        groupedListPiece($this->product, $this->size34, $this->b1, Garment::STATUS_RESERVED);

        // branch → only B1's groups
        Livewire::actingAs(adminUser())->test(GarmentList::class)
            ->set('branchFilter', $this->b1->id)
            ->assertSeeText('1 pc')
            ->assertDontSeeText('2 pcs');

        // status → only the reserved group
        Livewire::actingAs(adminUser())->test(GarmentList::class)
            ->set('statusFilter', Garment::STATUS_RESERVED)
            ->assertSeeText('1 pc')
            ->assertDontSeeText('2 pcs');

        // barcode search → the one piece's group, counted as one
        Livewire::actingAs(adminUser())->test(GarmentList::class)
            ->set('search', $atB2->barcode)
            ->assertSeeText('1 pc')
            ->assertSeeText('36')
            ->assertDontSeeText('2 pcs');
    });

    it("opens one group's pieces in the modal — only that group", function () {
        $a = groupedListPiece($this->product, $this->size34, $this->b1);
        $b = groupedListPiece($this->product, $this->size36, $this->b1);
        $other = groupedListPiece($this->product, $this->size34, $this->b2);

        Livewire::actingAs(adminUser())
            ->test(GarmentList::class)
            ->call('showPieces', $this->product->id, $this->b1->id, Garment::STATUS_AVAILABLE)
            ->assertSet('piecesGroup', ['product_id' => $this->product->id, 'branch_id' => $this->b1->id, 'status' => Garment::STATUS_AVAILABLE])
            ->assertSee($a->barcode)
            ->assertSee($b->barcode)
            ->assertDontSee($other->barcode)
            ->assertSeeText('DD · B1 · Available · 2 pcs')
            ->call('closePieces')
            ->assertSet('piecesGroup', null)
            ->assertDontSee($a->barcode);
    });

    it('the PIECES view is the original per-piece table', function () {
        $a = groupedListPiece($this->product, $this->size34, $this->b1);
        $b = groupedListPiece($this->product, $this->size36, $this->b2);

        Livewire::actingAs(adminUser())
            ->test(GarmentList::class)
            ->set('viewMode', 'pieces')
            ->assertSet('viewMode', 'pieces')
            ->assertSee($a->barcode)
            ->assertSee($b->barcode)
            ->assertSeeText('Serial');
    });

    it('every role that sees garments sees the grouped view (no new route, no new token)', function () {
        groupedListPiece($this->product, $this->size34, $this->b1);

        expect($this->actingAs(supervisor($this->b1))->get(route('garments.index'))->status())->toBe(200)
            ->and($this->actingAs(salesperson($this->b1))->get(route('garments.index'))->status())->toBe(200);
    });

    it('structural guard: kit resolution, directive balance, no off-brand / onclick / wire:confirm, compiles', function () {
        $kit = [];
        foreach (glob(resource_path('views/components/ui/*.blade.php')) as $file) {
            $kit[] = basename($file, '.blade.php');
        }
        foreach (glob(resource_path('views/components/ui/*/*.blade.php')) as $file) {
            $kit[] = basename(dirname($file)).'.'.basename($file, '.blade.php');
        }
        $compiler = new BladeCompiler(app('files'), storage_path('framework/views'));

        foreach (['list.blade.php', '_pieces.blade.php'] as $name) {
            $view = resource_path('views/livewire/inventory/garments/'.$name);
            $source = file_get_contents($view);

            preg_match_all('/<x-ui\.([a-z.-]+)/', $source, $matches);
            foreach ($matches[1] as $used) {
                expect(in_array($used, $kit, true))->toBeTrue($name.' uses x-ui.'.$used);
            }

            foreach (['@if' => '@endif', '@foreach' => '@endforeach', '@forelse' => '@endforelse', '@php' => '@endphp'] as $open => $close) {
                expect(substr_count($source, $open))->toBe(substr_count($source, $close), "{$name} {$open}/{$close}");
            }

            expect(preg_match('/(indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]/', $source))->toBe(0, $name.' off-brand')
                ->and(preg_match('/\bonclick\s*=/', $source))->toBe(0)
                ->and(str_contains($source, 'wire:confirm'))->toBeFalse();

            $compiled = $compiler->compileString($source);
            $tmp = tempnam(sys_get_temp_dir(), 'ggl').'.php';
            file_put_contents($tmp, $compiled);
            exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
            @unlink($tmp);
            expect($code)->toBe(0, $name.' compiles: '.trim(implode(' ', $out)));
        }
    });
});
