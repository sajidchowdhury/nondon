<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The bulk image upload (owner request, 2026-12-28) — the SECOND of the
 * two upload systems. Products imported from the workbook carry an image
 * NAME (e.g. "001.png"); this surface takes the actual FILES, drag-and-drop,
 * ≤5 per drop, each < 1 MB (config-backed ceilings — small batches so the
 * server never chews on a long upload), and stores them under
 * product-images/ on the PUBLIC disk KEEPING their original names.
 *
 * That is the whole linking mechanism: a stored file whose name equals a
 * product's `image` value is that product's photo. Re-uploading a file
 * replaces the previous one (storeAs overwrites) — a cheap photo fix.
 *
 * Unlike expense/stock-count evidence, catalog photos are presentation
 * media for every catalog viewer (POS included) — hence the public disk.
 */
class ProductImageService
{
    /**
     * Store a batch of uploads, keeping original names; report per-file
     * matching against products.
     *
     * @param  array<int, UploadedFile>  $files  Livewire temporary uploads
     * @return list<array{name: string, ok: bool, reason: string, matched: int}>
     */
    public function store(User $actor, array $files): array
    {
        $disk = (string) config('nondon.catalog.product_image_disk');
        $directory = (string) config('nondon.catalog.product_image_dir');
        $allowed = (array) config('nondon.catalog.product_image_allowed_extensions');
        $maxKb = (int) config('nondon.catalog.product_image_max_kb');

        $results = [];

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $original = (string) $file->getClientOriginalName();
            $safeName = $this->safeName($original, $allowed);

            if ($safeName === null) {
                $results[] = ['name' => $original, 'ok' => false, 'reason' => __('Not an accepted image name (jpg, jpeg, png, webp).'), 'matched' => 0];

                continue;
            }

            $sizeKb = (int) ceil($file->getSize() / 1024);

            if ($sizeKb > $maxKb) {
                $results[] = ['name' => $original, 'ok' => false, 'reason' => __(':kb KB — over the :max KB ceiling.', ['kb' => $sizeKb, 'max' => $maxKb]), 'matched' => 0];

                continue;
            }

            // Same name ⇒ overwrite: a re-upload IS the photo fix.
            $file->storeAs($directory, $safeName, ['disk' => $disk]);

            $results[] = [
                'name' => $safeName,
                'ok' => true,
                'reason' => '',
                'matched' => Product::query()->where('image', $safeName)->count(),
            ];
        }

        return $results;
    }

    /**
     * Catalog photo stats for the upload page: how many products carry a
     * photo reference, how many files are stored, and which stored files
     * are still waiting for a product to reference them.
     *
     * @return array{products_with_image: int, total_products: int, stored_files: int, unmatched_files: list<string>}
     */
    public function stats(): array
    {
        $disk = Storage::disk((string) config('nondon.catalog.product_image_disk'));
        $directory = (string) config('nondon.catalog.product_image_dir');

        $referenced = Product::query()
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->pluck('image')
            ->all();

        // First run: the directory does not exist yet — zero files, not an error.
        $stored = $disk->exists($directory)
            ? array_map(
                fn (string $path): string => basename($path),
                $disk->files($directory),
            )
            : [];

        return [
            'products_with_image' => count($referenced),
            'total_products' => (int) Product::count(),
            'stored_files' => count($stored),
            'unmatched_files' => array_values(array_diff($stored, $referenced)),
        ];
    }

    /**
     * A storable catalog photo name: bare file name, safe characters, an
     * accepted image extension. This is the EXACT name the workbook's
     * Image column must repeat.
     *
     * @param  array<int, string>  $allowed
     */
    public function safeName(string $original, array $allowed): ?string
    {
        // A BARE file name only. No basename() here on purpose: stripping a
        // path would silently accept "../evil.png" and "folder/001.png" under
        // their last segment, where the contract (and the test) says refuse —
        // browsers send bare names, so anything with a separator is spoofed.
        $name = trim($original);

        if ($name === '' || $name[0] === '.') {
            return null;
        }

        // Letters, digits, dot, underscore and dash only — "/" and "\" fail here.
        if (preg_match('/^[A-Za-z0-9._-]{1,250}$/', $name) !== 1) {
            return null;
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($extension, $allowed, true) ? $name : null;
    }
}
