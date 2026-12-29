<?php

use App\Modules\Catalog\Http\Livewire\Products\ProductImageUpload;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\ProductImageService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    Storage::fake('public');
});

/**
 * A fake image for the drop zone. Hand it to ->set('files', […]) as a plain
 * UploadedFile: Livewire's test harness then runs the REAL upload pipeline
 * (_startUpload → the temporary file on its unit-test disk → _finishUpload),
 * which is what the browser does. Building the TemporaryUploadedFile by hand
 * (the first version of this helper) skipped that and hit
 * "Disk [tmp-for-tests] does not have a configured driver".
 */
function liveImage(string $name, int $kb = 20): UploadedFile
{
    return UploadedFile::fake()->image($name, 10, 10)->size($kb);
}

describe('bulk image upload — the second upload system', function () {
    it('stores the file keeping its name and reports the linked product', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        // A product already references this exact file name (from the workbook).
        Product::factory()->create(['code' => 'D-IMG-1', 'image' => '001.png']);

        Livewire::test(ProductImageUpload::class)
            ->set('files', [liveImage('001.png')])
            ->call('upload')
            ->assertHasNoErrors()
            ->assertSet('results', fn (?array $results) => $results !== null
                && $results[0]['name'] === '001.png'
                && $results[0]['ok'] === true
                && $results[0]['matched'] === 1);

        Storage::disk('public')->assertExists('product-images/001.png');
    });

    it('stores files with no matching product yet (links later automatically)', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductImageUpload::class)
            ->set('files', [liveImage('005.png')])
            ->call('upload')
            ->assertHasNoErrors();

        Storage::disk('public')->assertExists('product-images/005.png');

        // The workbook imports LATER with image 005.png — the link is by name.
        Product::factory()->create(['code' => 'D-IMG-2', 'image' => '005.png']);

        expect(app(ProductImageService::class)->stats()['products_with_image'])->toBe(1);
        expect(app(ProductImageService::class)->stats()['unmatched_files'])->toBe([]);
    });

    it('overwrites a same-name file (re-upload replaces the photo)', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Storage::disk('public')->put('product-images/010.png', 'old-bytes');

        Livewire::test(ProductImageUpload::class)
            ->set('files', [liveImage('010.png')])
            ->call('upload')
            ->assertHasNoErrors();

        $disk = Storage::disk('public');
        $disk->assertExists('product-images/010.png');

        // One file, not a duplicate with a suffixed name.
        expect(count($disk->files('product-images')))->toBe(1);
    });

    it('rejects a batch larger than 5 files', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $six = collect(range(1, 6))->map(fn ($i) => liveImage("0{$i}.png"))->all();

        Livewire::test(ProductImageUpload::class)
            ->set('files', $six)
            ->call('upload')
            ->assertHasErrors(['files']);
    });

    it('rejects images over the 1 MB ceiling', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductImageUpload::class)
            ->set('files', [liveImage('big.png', 1025)])
            ->call('upload')
            ->assertHasErrors(['files.0']);
    });

    it('rejects non-image files', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $notAnImage = UploadedFile::fake()->create('notes.txt', 10, 'text/plain');

        Livewire::test(ProductImageUpload::class)
            ->set('files', [$notAnImage])
            ->call('upload')
            ->assertHasErrors(['files.0']);
    });

    it('denies the surface to non-admins', function () {
        $supervisor = supervisor(Branch::where('code', 'B1')->first());

        $this->actingAs($supervisor)->get(route('products.images'))->assertForbidden();
    });
});

describe('name matching rules', function () {
    it('accepts bare image file names only', function () {
        $service = app(ProductImageService::class);
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];

        expect($service->safeName('001.png', $allowed))->toBe('001.png');
        expect($service->safeName('Dress-Red_2.webp', $allowed))->toBe('Dress-Red_2.webp');
        expect($service->safeName('../evil.png', $allowed))->toBeNull();
        expect($service->safeName('folder/001.png', $allowed))->toBeNull();
        expect($service->safeName('.env', $allowed))->toBeNull();
        expect($service->safeName('photo.pdf', $allowed))->toBeNull();
        expect($service->safeName('no extension', $allowed))->toBeNull();
    });
});
