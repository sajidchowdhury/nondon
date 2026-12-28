<?php

namespace App\Modules\Catalog\Services;

use RuntimeException;
use ZipArchive;

/**
 * Minimal, dependency-free XLSX writer — the counterpart to XlsxReader.
 *
 * Writes the downloadable bulk-import template as a single-sheet workbook
 * using INLINE STRINGS (every cell is <c t="inlineStr"><is><t>…</t></is></c>),
 * so no sharedStrings part is needed and the output stays a few hundred
 * bytes of pure XML in a zip. Excel, Google Sheets and LibreOffice all open
 * it; XlsxReader round-trips it (the ProductImportTest reads back the
 * template to pin the header contract).
 *
 * Numeric-looking example values (prices) are written as real number cells
 * — EXCEPT values with a leading zero ("001" codes/sizes), which MUST stay
 * text or the zeros are lost when Excel re-saves the file.
 */
class XlsxWriter
{
    /**
     * Write headers + rows as sheet1 of a new .xlsx file.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     *
     * @throws RuntimeException when the PHP zip extension is missing or the
     *                          target path cannot be written
     */
    public static function write(string $path, array $headers, array $rows): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException(__('The PHP zip extension is required to build .xlsx files.'));
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException(__('The template file could not be created.'));
        }

        try {
            $zip->addFromString('[Content_Types].xml', self::contentTypes());
            $zip->addFromString('_rels/.rels', self::rootRels());
            $zip->addFromString('xl/workbook.xml', self::workbook());
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels());
            $zip->addFromString('xl/worksheets/sheet1.xml', self::sheet($headers, $rows));
        } finally {
            $zip->close();
        }
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private static function workbook(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Products" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private static function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private static function sheet(array $headers, array $rows): string
    {
        $columnCount = count($headers);

        $columns = '<cols>';

        for ($i = 0; $i < $columnCount; $i++) {
            $columns .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="18" customWidth="1"/>';
        }

        $columns .= '</cols>';

        $sheetData = '<row r="1">'.self::cells($headers, 1).'</row>';

        foreach ($rows as $rowIndex => $row) {
            $sheetData .= '<row r="'.($rowIndex + 2).'">'
                .self::cells($row, $rowIndex + 2)
                .'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$columns
            .'<sheetData>'.$sheetData.'</sheetData>'
            .'</worksheet>';
    }

    /**
     * @param  list<string>  $cells
     */
    private static function cells(array $cells, int $rowNumber): string
    {
        $xml = '';

        foreach (array_values($cells) as $index => $value) {
            $reference = self::columnLetter($index).$rowNumber;
            $text = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

            // Keep leading-zero strings text ("001" survives an Excel
            // re-save); clean integers/decimals become number cells.
            if (preg_match('/^\d+(\.\d+)?$/', (string) $value) === 1 && ! str_starts_with((string) $value, '0')) {
                $xml .= '<c r="'.$reference.'"><v>'.htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</v></c>';
            } else {
                $xml .= '<c r="'.$reference.'" t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
            }
        }

        return $xml;
    }

    /**
     * 0-based index → spreadsheet letters ("A", "B", … "AA").
     */
    private static function columnLetter(int $index): string
    {
        $letter = '';
        $index += 1;

        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $letter = chr(65 + $remainder).$letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }
}
