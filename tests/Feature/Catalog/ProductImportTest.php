<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\ProductImportException;
use App\Modules\Catalog\Services\ProductImportService;
use App\Modules\Catalog\Services\XlsxReader;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    Storage::fake('public');
});

/**
 * Build a real .xlsx workbook through the repo's own XlsxWriter so the
 * template → fill → import loop is exercised end to end.
 *
 * @return string local path of the workbook
 */
function buildWorkbook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'nondon-import-test-').'.xlsx';

    App\Modules\Catalog\Services\XlsxWriter::write(
        $path,
        App\Modules\Catalog\Services\ProductImportService::TEMPLATE_HEADERS,
        $rows,
    );

    return $path;
}

describe('template download', function () {
    it('streams a template workbook that round-trips through XlsxReader', function () {
        $admin = adminUser();

        $response = $this->actingAs($admin)->get(route('products.import.template'));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'nondon-template-read-').'.xlsx';
        file_put_contents($path, $response->getContent());

        $rows = XlsxReader::read($path);

        expect($rows[0])->toBe(ProductImportService::TEMPLATE_HEADERS);
        // The two example rows carry the documented column contract.
        expect(count($rows[1]))->toBe(count(ProductImportService::TEMPLATE_HEADERS));
        expect($rows[1][0])->toBe('D-001');
        expect($rows[1][4])->toBe('32,34,36');
        expect($rows[1][7])->toBe('001.png');

        unlink($path);
    });

    it('denies the template download to non-admins', function () {
        $supervisor = supervisor(Branch::where('code', 'B1')->first());

        $this->actingAs($supervisor)->get(route('products.import.template'))->assertForbidden();
    });
});

describe('workbook import', function () {
    it('imports valid rows as product + exploded sizes + ONE product-level price', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $path = buildWorkbook([
            ['D-100', 'Imported Dress', 'Dresses', 'Floral midi', '32,34,36', '1200', '950', '001.png'],
        ]);

        $summary = app(ProductImportService::class)->importFromPath($path, 'xlsx', $admin->id);

        expect($summary['imported'])->toBe(1);
        expect($summary['failed'])->toBe([]);
        expect($summary['skipped'])->toBe([]);

        $product = Product::where('code', 'D-100')->firstOrFail();

        expect(ProductSize::where('product_id', $product->id)->orderBy('size_label')->pluck('size_label')->all())
            ->toBe(['32', '34', '36']);
        expect($product->image)->toBe('001.png');

        $price = ProductPrice::query()
            ->where('product_id', $product->id)
            ->whereNull('product_size_id')
            ->whereNull('effective_to')
            ->first();

        expect($price)->not()->toBeNull();
        expect((float) $price->standard_price)->toBe(1200.0);
        expect((float) $price->minimum_price)->toBe(950.0);

        unlink($path);
    });

    it('imports a .csv with the same header contract', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $path = tempnam(sys_get_temp_dir(), 'nondon-import-test-').'.csv';

        // The Sizes cell CONTAINS commas — in CSV it must be quoted (Excel
        // does that automatically when saving a sheet as CSV).
        file_put_contents($path, implode("\n", [
            'Code,Name,Category,Description,Sizes (comma separated),Standard Price,Minimum Price,Image (file name only)',
            'D-200,CSV Dress,Dresses,,"38,40",1500,1200,002.png',
        ]));

        $summary = app(ProductImportService::class)->importFromPath($path, 'csv', $admin->id);

        expect($summary['imported'])->toBe(1);

        $product = Product::where('code', 'D-200')->firstOrFail();
        expect(ProductSize::where('product_id', $product->id)->pluck('size_label')->all())->toBe(['38', '40']);

        unlink($path);
    });

    it('skips duplicate codes and reports failed rows without blocking the batch', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        // A pre-existing product so one row hits the duplicate path.
        Product::factory()->create(['code' => 'D-EXISTS']);

        $path = buildWorkbook([
            ['D-300', 'Good Dress', 'Dresses', '', '32,34', '1000', '800', ''],
            ['D-EXISTS', 'Dup Dress', 'Dresses', '', '32', '1000', '800', ''],
            ['D-301', 'Bad Price', 'Dresses', '', '32', 'abc', '800', ''],
            ['D-302', 'Min Over Std', 'Dresses', '', '32', '500', '900', ''],
            ['', 'No Code', 'Dresses', '', '32', '500', '400', ''],
        ]);

        $summary = app(ProductImportService::class)->importFromPath($path, 'xlsx', $admin->id);

        expect($summary['imported'])->toBe(1);
        expect($summary['skipped'])->toHaveCount(1);
        expect($summary['skipped'][0]['code'])->toBe('D-EXISTS');
        expect($summary['failed'])->toHaveCount(3);

        $failedReasons = collect($summary['failed'])->pluck('reason')->implode(' | ');
        expect($failedReasons)->toContain('number');
        expect($failedReasons)->toContain('higher than');
        expect($failedReasons)->toContain('required');

        // Only the valid row landed.
        expect(Product::where('code', 'D-300')->exists())->toBeTrue();
        expect(Product::where('code', 'D-301')->exists())->toBeFalse();

        unlink($path);
    });

    it('reports how many referenced photos are still waiting for upload', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $path = buildWorkbook([
            ['D-400', 'Waiting Dress', 'Dresses', '', '32', '1000', '800', '003.png'],
            ['D-401', 'Ready Dress', 'Dresses', '', '34', '1000', '800', '004.png'],
        ]);

        // 004.png already uploaded — 003.png still pending.
        Storage::disk('public')->put('product-images/004.png', 'fake-image-bytes');

        $summary = app(ProductImportService::class)->importFromPath($path, 'xlsx', $admin->id);

        expect($summary['images_expected'])->toBe(2);
        expect($summary['images_ready'])->toBe(1);

        unlink($path);
    });

    it('rejects files without the required columns before touching the database', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $path = tempnam(sys_get_temp_dir(), 'nondon-import-test-').'.xlsx';

        // A workbook whose header row is junk (missing Code/Name/Sizes/prices).
        App\Modules\Catalog\Services\XlsxWriter::write($path, ['Stuff', 'Nonsense'], [['a', 'b']]);

        expect(fn () => app(ProductImportService::class)->importFromPath($path, 'xlsx', $admin->id))
            ->toThrow(ProductImportException::class);

        expect(Product::count())->toBe(0);

        unlink($path);
    });

    it('rejects unsupported file types with a named error', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $path = tempnam(sys_get_temp_dir(), 'nondon-import-test-').'.xyz';
        file_put_contents($path, 'junk');

        expect(fn () => app(ProductImportService::class)->importFromPath($path, 'xyz', $admin->id))
            ->toThrow(ProductImportException::class);

        unlink($path);
    });
});

describe('import surface authorization', function () {
    it('shows the import page to admin and denies others', function () {
        $admin = adminUser();
        $this->actingAs($admin)->get(route('products.import'))->assertOk();

        $supervisor = supervisor(Branch::where('code', 'B1')->first());
        $this->actingAs($supervisor)->get(route('products.import'))->assertForbidden();
    });
});
