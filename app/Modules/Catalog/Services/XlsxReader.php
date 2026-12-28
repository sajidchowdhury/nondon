<?php

namespace App\Modules\Catalog\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Minimal, dependency-free XLSX reader for the catalog bulk import.
 *
 * The workbook format is a ZIP of XML parts (ECMA-376). Rather than pulling
 * phpoffice/phpspreadsheet (a heavy dependency the Dockerfile has no room
 * for — composer.lock regeneration is tracked debt), this reads exactly what
 * the import needs: the FIRST worksheet of the workbook as a matrix of
 * strings. It understands:
 *
 *   - shared strings (t="s") — how Excel and Google Sheets save text cells
 *   - inline strings (t="inlineStr") — how this repo's XlsxWriter emits them
 *   - formula results (t="str"), booleans (t="b") and raw numbers (no t)
 *   - sparse rows/cells (cells carry r="B7" refs; gaps become '' cells)
 *   - rich-text shared strings (<si><r><t>a</t><t>b</t></si> → "ab")
 *
 * Dates are NOT converted: Excel stores them as numeric serials, and the
 * import template has no date columns — a date-typed cell would arrive as
 * its serial number, which is why the template marks every column as text
 * guidance in the header labels instead.
 */
class XlsxReader
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELS_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PKG_RELS_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /**
     * Read the first worksheet into a matrix of strings.
     *
     * @return list<list<string>> Row 0 is the header row. Every row is
     *                             padded to the width of the widest row so
     *                             column indexes are stable across rows.
     *
     * @throws RuntimeException when the file is not a readable workbook
     */
    public static function read(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException(__('The PHP zip extension is required to read .xlsx files.'));
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException(__('The uploaded file is not a readable Excel workbook.'));
        }

        try {
            $sheetXml = $zip->getFromName(self::firstSheetPath($zip));

            if ($sheetXml === false) {
                throw new RuntimeException(__('The workbook has no readable worksheet.'));
            }

            $sheet = simplexml_load_string($sheetXml);

            if ($sheet === false) {
                throw new RuntimeException(__('The workbook\'s worksheet XML is malformed.'));
            }

            return self::rows($sheet, self::sharedStrings($zip));
        } finally {
            $zip->close();
        }
    }

    /**
     * Resolve the first sheet's part path via workbook.xml + its rels,
     * falling back to the conventional sheet1.xml.
     */
    private static function firstSheetPath(ZipArchive $zip): string
    {
        $fallback = 'xl/worksheets/sheet1.xml';

        $workbookRaw = $zip->getFromName('xl/workbook.xml');
        $relsRaw = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookRaw === false || $relsRaw === false) {
            return $fallback;
        }

        $workbook = simplexml_load_string($workbookRaw);
        $rels = simplexml_load_string($relsRaw);

        if ($workbook === false || $rels === false) {
            return $fallback;
        }

        $sheets = self::ns($workbook)->sheet ?? [];
        $firstSheet = null;

        foreach ($sheets as $sheet) {
            $firstSheet = $sheet;

            break;
        }

        if ($firstSheet === null) {
            return $fallback;
        }

        $relationshipId = (string) ($firstSheet->attributes(self::RELS_NS)->id ?? '');

        if ($relationshipId === '') {
            return $fallback;
        }

        $relationshipList = $rels->children(self::PKG_RELS_NS)->Relationship ?? [];

        foreach ($relationshipList as $relationship) {
            if ((string) $relationship->attributes()->Id === $relationshipId) {
                $target = (string) $relationship->attributes()->Target;

                if ($target !== '') {
                    // Absolute ("/xl/…") vs part-relative ("worksheets/sheet1.xml").
                    if (str_starts_with($target, '/')) {
                        return ltrim($target, '/');
                    }

                    if (str_starts_with($target, 'xl/')) {
                        return $target;
                    }

                    return 'xl/'.ltrim($target, '/');
                }
            }
        }

        return $fallback;
    }

    /**
     * @return list<string> shared-string table indexed by its `t="s"` index
     */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $raw = $zip->getFromName('xl/sharedStrings.xml');

        if ($raw === false) {
            return [];
        }

        $xml = simplexml_load_string($raw);

        if ($xml === false) {
            return [];
        }

        $shared = [];

        foreach (self::ns($xml)->si ?? [] as $item) {
            $shared[] = self::textOf($item);
        }

        return $shared;
    }

    /**
     * @param  array<int, string>  $shared
     * @return list<list<string>>
     */
    private static function rows(SimpleXMLElement $sheet, array $shared): array
    {
        $sheetData = self::ns($sheet)->sheetData ?? null;

        if ($sheetData === null) {
            return [];
        }

        $rawRows = [];
        $widest = 0;
        $expectedIndex = 0;

        foreach ($sheetData->row ?? [] as $row) {
            $cells = [];

            foreach ($row->children(self::MAIN_NS)->c ?? [] as $cell) {
                $reference = (string) ($cell->attributes()->r ?? '');
                $column = $reference !== ''
                    ? self::columnIndex($reference)
                    : count($cells);

                $cells[$column] = self::cellValue($cell, $shared);
            }

            if ($cells !== []) {
                $widest = max($widest, max(array_keys($cells)) + 1);
            }

            // Excel omits <row> elements for blank rows — honour the row's
            // r attribute so the matrix index always equals the spreadsheet
            // position (index 0 = row 1) even with gaps.
            $rowNumber = (int) ($row->attributes()->r ?? 0);
            $index = $rowNumber > 0 ? $rowNumber - 1 : $expectedIndex;
            $expectedIndex = $index + 1;

            while (count($rawRows) < $index) {
                $rawRows[] = [];
            }

            $rawRows[$index] = $cells;
        }

        // Normalize every row to the same width — gaps read as ''.
        $rows = [];

        foreach ($rawRows as $cells) {
            $normalized = [];

            for ($i = 0; $i < $widest; $i++) {
                $normalized[$i] = $cells[$i] ?? '';
            }

            $rows[] = $normalized;
        }

        return $rows;
    }

    /**
     * Extract one cell's text, honouring the cell `t` type.
     *
     * @param  array<int, string>  $shared
     */
    private static function cellValue(SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) ($cell->attributes()->t ?? '');

        if ($type === 'inlineStr') {
            return self::textOf($cell);
        }

        $value = $cell->children(self::MAIN_NS)->v ?? null;

        if ($value === null || (string) $value === '') {
            return '';
        }

        if ($type === 's') {
            return $shared[(int) (string) $value] ?? '';
        }

        if ($type === 'b') {
            return ((string) $value) === '1' ? 'TRUE' : 'FALSE';
        }

        // t="str" (formula result), t="n" and no t — the raw text is the value.
        return (string) $value;
    }

    /**
     * Concatenate every <t> descendant (plain <si><t> and rich-text runs).
     */
    private static function textOf(SimpleXMLElement $node): string
    {
        $text = '';

        $parts = $node->xpath('.//*[local-name()="t"]');

        foreach ($parts as $part) {
            $text .= (string) $part;
        }

        return $text;
    }

    /**
     * The worksheet root namespaced view, or the un-namespaced fallback for
     * hand-crafted XML files.
     */
    private static function ns(SimpleXMLElement $xml): SimpleXMLElement
    {
        $namespaced = $xml->children(self::MAIN_NS);

        return $namespaced->count() > 0 ? $namespaced : $xml->children();
    }

    /**
     * "BC7" → column index of BC (0-based).
     */
    private static function columnIndex(string $reference): int
    {
        $letters = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $reference));
        $index = 0;

        foreach (str_split($letters) as $character) {
            $index = $index * 26 + (ord($character) - 64);
        }

        return max(0, $index - 1);
    }
}
