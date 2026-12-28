<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The bulk product import (owner request, 2026-12-28).
 *
 * Two upload systems keep the server load flat:
 *
 *   1. THIS — a filled template workbook (.xlsx or .csv) is uploaded and
 *      each row becomes product + sizes + ONE price. The Sizes cell is a
 *      comma-separated list ("32,34,36") exploded into one product_size row
 *      per label. The price is PRODUCT-LEVEL (product_size_id = null) —
 *      the existing PriceService resolution already makes every size sell
 *      at the product price, so size-wise pricing is never needed.
 *      The Image cell carries the file NAME only ("001.png"); the actual
 *      photo arrives later through the bulk image upload (ProductImageService)
 *      whose stored filename matches this value.
 *
 *   2. ProductImageService — drag-and-drop photos (≤5 per drop, each <1 MB).
 *
 * Rows are validated one by one: valid rows import inside ONE transaction
 * (in file order, iron-rule-4 style), duplicate-code rows are SKIPPED with
 * a reason, invalid rows FAIL with a reason and row number — one bad row
 * never blocks the batch, and the summary tells the owner exactly what to
 * fix.
 */
class ProductImportService
{
    /** The exact header contract the template writes and the import reads. */
    public const TEMPLATE_HEADERS = [
        'Code',
        'Name',
        'Category',
        'Description',
        'Sizes (comma separated)',
        'Standard Price',
        'Minimum Price',
        'Image (file name only)',
    ];

    /** Two filled example rows ship inside the template. */
    private const TEMPLATE_EXAMPLES = [
        ['D-001', 'Summer Dress', 'Dresses', 'Floral print midi dress', '32,34,36', '1200', '950', '001.png'],
        ['D-002', 'Winter Gown', 'Gowns', '', '38,40', '1800', '1500', '002.png'],
    ];

    public function __construct(private ProductService $products)
    {
    }

    /**
     * Build the template workbook binary (XlsxWriter inline-string sheet).
     */
    public function buildTemplate(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nondon-import-template-');

        if ($path === false) {
            throw new RuntimeException(__('The template file could not be created.'));
        }

        try {
            XlsxWriter::write($path, self::TEMPLATE_HEADERS, self::TEMPLATE_EXAMPLES);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Import a filled workbook.
     *
     * @param  string  $path  local path of the uploaded workbook
     * @param  string  $extension  the upload's extension (xlsx | csv | txt)
     * @param  int  $createdBy  acting user id (stamped on every product)
     * @return array{
     *     total: int,
     *     imported: int,
     *     skipped: list<array{row: int, code: string, reason: string}>,
     *     failed: list<array{row: int, code: string, reason: string}>,
     *     images_expected: int,
     *     images_ready: int,
     * }
     *
     * @throws ProductImportException when the file cannot be read at all
     */
    public function importFromPath(string $path, string $extension, int $createdBy): array
    {
        $extension = strtolower($extension);

        if (in_array($extension, ['csv', 'txt'], true)) {
            $rows = $this->readCsv($path);
        } elseif ($extension === 'xlsx') {
            $rows = XlsxReader::read($path);
        } else {
            throw new ProductImportException(__('Unsupported file type — upload an .xlsx workbook or a .csv file.'));
        }

        // Drop fully-blank rows but KEEP their index mapping: the matrix
        // index IS the spreadsheet position (index 0 = spreadsheet row 1,
        // the header), so the summary can point the owner at the exact
        // Excel row. Header handled explicitly — no array_shift, whose
        // numeric-key renumbering would skew blank-row positions.
        $headerRow = null;
        $dataRows = [];

        foreach ($rows as $index => $row) {
            if ($this->rowIsBlank($row)) {
                continue;
            }

            if ($headerRow === null) {
                $headerRow = $row;

                continue;
            }

            $dataRows[$index] = $row;
        }

        if ($dataRows === []) {
            throw new ProductImportException(__('The file has no data rows under the header row.'));
        }

        $columnIndex = $this->headerMap($headerRow ?? []);

        $imported = 0;
        $skipped = [];
        $failed = [];
        $validRows = [];

        foreach ($dataRows as $index => $row) {
            $rowNumber = $index + 1;
            $parsed = $this->parseRow($row, $columnIndex);

            if ($parsed === null) {
                continue; // blank row (already filtered) — unreachable but safe
            }

            if ($parsed['error'] !== null) {
                $failed[] = ['row' => $rowNumber, 'code' => $parsed['code'], 'reason' => $parsed['error']];

                continue;
            }

            // Duplicate codes never overwrite or block the batch — skip with a reason.
            if (Product::where('code', $parsed['code'])->exists()) {
                $skipped[] = ['row' => $rowNumber, 'code' => $parsed['code'], 'reason' => __('Product code already exists — row skipped.')];

                continue;
            }

            $validRows[] = ['row' => $rowNumber, 'data' => $parsed['data']];
        }

        // In-file duplicate codes (two rows claiming the same code).
        $seen = [];

        foreach ($validRows as $key => $entry) {
            $code = $entry['data']['code'];

            if (isset($seen[$code])) {
                unset($validRows[$key]);
                $skipped[] = ['row' => $entry['row'], 'code' => $code, 'reason' => __('Duplicate code inside the file — row skipped.')];

                continue;
            }

            $seen[$code] = true;
        }

        $validRows = array_values($validRows);

        // ALL valid rows in ONE transaction (file order), so a mid-batch
        // failure rolls the whole import back to a clean state.
        DB::transaction(function () use ($validRows, $createdBy, &$imported) {
            foreach ($validRows as $entry) {
                $this->products->create($entry['data'] + ['created_by' => $createdBy]);
                $imported++;
            }
        });

        return $this->summarise($validRows, $imported, $skipped, $failed);
    }

    /**
     * Map normalized header names → column index; throws when a REQUIRED
     * column is missing (the whole file is unreadable to us).
     *
     * @param  list<string>  $headerRow
     * @return array<string, int>
     *
     * @throws ProductImportException
     */
    private function headerMap(array $headerRow): array
    {
        $map = [];

        foreach ($headerRow as $index => $raw) {
            $label = Str::of((string) $raw)->trim()->lower()->toString();

            if ($label === '') {
                continue;
            }

            $map[] = ['label' => $label, 'index' => $index];
        }

        $resolve = function (array $matchers) use ($map): ?int {
            foreach ($matchers as $matcher) {
                foreach ($map as $entry) {
                    if (str_starts_with($entry['label'], $matcher)) {
                        return $entry['index'];
                    }
                }
            }

            return null;
        };

        // Tolerant matching: "Sizes (comma separated)" matches "sizes",
        // "Standard Price (৳)" matches "standard price", etc.
        $columns = [
            'code' => $resolve(['code']),
            'name' => $resolve(['name']),
            'category' => $resolve(['category']),
            'description' => $resolve(['description']),
            'sizes' => $resolve(['sizes']),
            'standard_price' => $resolve(['standard price', 'standard_price', 'price']),
            'minimum_price' => $resolve(['minimum price', 'minimum_price', 'min price']),
            'image' => $resolve(['image', 'photo']),
        ];

        $missing = [];

        foreach (['code', 'name', 'sizes', 'standard_price', 'minimum_price'] as $required) {
            if ($columns[$required] === null) {
                $missing[] = $required;
            }
        }

        if ($missing !== []) {
            throw new ProductImportException(
                __('Missing required column(s): :columns — use the downloadable template as-is.', ['columns' => implode(', ', $missing)])
            );
        }

        return $columns;
    }

    /**
     * Validate ONE data row → create() payload, or a named error.
     *
     * @param  list<string>  $row
     * @param  array<string, int|null>  $columns
     * @return array<string, mixed>
     */
    private function parseRow(array $row, array $columns): array
    {
        $cell = fn (string $key): string => isset($columns[$key]) ? trim((string) ($row[$columns[$key]] ?? '')) : '';

        $code = $cell('code');
        $name = $cell('name');
        $category = $cell('category');
        $description = $cell('description');
        $sizesRaw = $cell('sizes');
        $standardRaw = $cell('standard_price');
        $minimumRaw = $cell('minimum_price');
        $image = $cell('image');

        $fail = fn (string $reason): array => ['error' => $reason, 'code' => $code];

        if ($code === '') {
            return $fail(__('Product code is required.'));
        }

        if (mb_strlen($code) > 50) {
            return $fail(__('Product code is longer than 50 characters.'));
        }

        if ($name === '') {
            return $fail(__('Product name is required.'));
        }

        if (mb_strlen($name) > 255) {
            return $fail(__('Product name is longer than 255 characters.'));
        }

        if (mb_strlen($category) > 100) {
            return $fail(__('Category is longer than 100 characters.'));
        }

        if (mb_strlen($description) > 2000) {
            return $fail(__('Description is longer than 2000 characters.'));
        }

        // Sizes: "32,34,36" → ['32','34','36'] — the exact explode contract
        // the owner described. Mixed separators ("32, 34,36") are tolerated.
        $sizes = collect(preg_split('/[,\n]+/u', $sizesRaw) ?: [])
            ->map(fn (string $label): string => trim($label))
            ->filter(fn (string $label): bool => $label !== '')
            ->unique()
            ->values()
            ->all();

        if ($sizes === []) {
            return $fail(__('At least one size is required (e.g. 32,34,36).'));
        }

        foreach ($sizes as $size) {
            if (mb_strlen($size) > 20) {
                return $fail(__('Size :label is longer than 20 characters.', ['label' => $size]));
            }
        }

        $standard = $this->normalizeNumber($standardRaw);

        if ($standard === null) {
            return $fail(__('Standard price must be a number.'));
        }

        if ((float) $standard < 0) {
            return $fail(__('Standard price cannot be negative.'));
        }

        $minimum = $this->normalizeNumber($minimumRaw);

        if ($minimum === null) {
            return $fail(__('Minimum price must be a number.'));
        }

        if ((float) $minimum < 0) {
            return $fail(__('Minimum price cannot be negative.'));
        }

        if ((float) $minimum > (float) $standard) {
            return $fail(__('Minimum price cannot be higher than the standard price.'));
        }

        if ($image !== '' && $this->safeImageName($image) === null) {
            return $fail(__('Image must be a plain file name like 001.png (jpg, jpeg, png, webp).'));
        }

        return [
            'error' => null,
            'code' => $code,
            'data' => [
                'code' => $code,
                'name' => $name,
                'description' => $description !== '' ? $description : null,
                'category' => $category !== '' ? $category : null,
                'image' => $image !== '' ? $image : null,
                'sizes' => $sizes,
                'standard_price' => (float) $standard,
                'minimum_price' => (float) $minimum,
            ],
        ];
    }

    /**
     * A template image cell must be a bare file name — the SAME string the
     * bulk image upload will store, so the name match links them.
     */
    private function safeImageName(string $raw): ?string
    {
        $name = basename(str_replace('\\', '/', $raw));

        if ($name === '' || $name[0] === '.') {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9._-]{1,250}$/', $name) !== 1) {
            return null;
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (! in_array($extension, (array) config('nondon.catalog.product_image_allowed_extensions'), true)) {
            return null;
        }

        return $name;
    }

    /**
     * "1,200" / "1200.50" / "1200" → numeric string; anything else → null.
     */
    private function normalizeNumber(string $raw): ?string
    {
        $value = str_replace(' ', '', trim($raw));

        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $value) === 1) {
            $value = str_replace(',', '', $value);
        }

        return is_numeric($value) ? $value : null;
    }

    private function rowIsBlank(array $row): bool
    {
        return array_filter($row, fn ($cell) => trim((string) $cell) !== '') === [];
    }

    /**
     * Read a .csv with the same header contract; strips the UTF-8 BOM.
     *
     * @return list<list<string>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new ProductImportException(__('The CSV file could not be read.'));
        }

        $rows = [];

        while (($row = fgetcsv($handle, 0, ',')) !== false) {
            if (isset($row[0])) {
                $row[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
            }

            $rows[] = array_map(fn ($cell) => (string) ($cell ?? ''), $row);
        }

        fclose($handle);

        if ($rows === []) {
            throw new ProductImportException(__('The CSV file is empty.'));
        }

        return $rows;
    }

    /**
     * Final summary, including how many referenced photos are still waiting
     * for their bulk image upload.
     *
     * @param  list<array{row: int, data: array<string, mixed>}>  $validRows
     * @param  list<array{row: int, code: string, reason: string}>  $skipped
     * @param  list<array{row: int, code: string, reason: string}>  $failed
     * @return array{total: int, imported: int, skipped: list<array{row: int, code: string, reason: string}>, failed: list<array{row: int, code: string, reason: string}>, images_expected: int, images_ready: int}
     */
    private function summarise(array $validRows, int $imported, array $skipped, array $failed): array
    {
        $disk = Storage::disk((string) config('nondon.catalog.product_image_disk'));
        $directory = (string) config('nondon.catalog.product_image_dir');

        $imageNames = [];

        foreach ($validRows as $entry) {
            $image = $entry['data']['image'];

            if (is_string($image) && $image !== '') {
                $imageNames[$image] = true;
            }
        }

        $ready = 0;

        foreach (array_keys($imageNames) as $name) {
            if ($disk->exists($directory.'/'.$name)) {
                $ready++;
            }
        }

        return [
            'total' => $imported + count($skipped) + count($failed),
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
            'images_expected' => count($imageNames),
            'images_ready' => $ready,
        ];
    }
}
