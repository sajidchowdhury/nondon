<?php

namespace App\Modules\Catalog\Services;

use RuntimeException;

/**
 * Thrown when a bulk import cannot START (unreadable workbook, wrong
 * headers) — as opposed to per-row problems, which the import SKIPS and
 * reports back in its summary so one bad row never blocks the batch.
 */
class ProductImportException extends RuntimeException
{
}
