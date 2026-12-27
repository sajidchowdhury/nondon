<?php

namespace App\Modules\StockCount\Support;

use App\Modules\StockCount\Exceptions\StockCountException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * EvidenceStore — the PRIVATE-disk evidence uploader shared by the
 * stock-control flows (Session 7.4's count lines, Session 7.5's recovery
 * reports; the 6.5 expense pattern): a valid upload, within the config
 * ceiling (`nondon.stock_counts.evidence_*`), the type read from the file
 * CONTENT (the guessed extension, never the client name), stored under the
 * caller's directory on the `local` disk (root storage/app/private — never
 * the public disk or the public symlink), a deterministic basename the
 * caller composes. Every refusal is named; the caller deletes on failure
 * (delete() accepts null for the no-evidence case).
 */
final class EvidenceStore
{
    /** The private disk the evidence lives on (root storage/app/private). */
    public const DISK = 'local';

    /**
     * Validate + store one evidence file.
     *
     * @throws StockCountException evidence_rejected
     */
    public static function store(UploadedFile $file, string $directory, string $basename): string
    {
        if (! $file->isValid()) {
            throw StockCountException::evidenceRejected(sprintf('the upload did not complete (error code %d)', $file->getError()));
        }

        $maxKb = (int) config('nondon.stock_counts.evidence_max_kb');
        $sizeKb = (int) ceil($file->getSize() / 1024);

        if ($sizeKb > $maxKb) {
            throw StockCountException::evidenceRejected(sprintf('%d KB exceeds the %d KB ceiling', $sizeKb, $maxKb));
        }

        $allowed = (array) config('nondon.stock_counts.evidence_allowed_extensions', []);
        $extension = strtolower((string) ($file->guessExtension() ?? $file->getClientOriginalExtension()));

        if (! in_array($extension, $allowed, true)) {
            throw StockCountException::evidenceRejected(sprintf('type "%s" is not among %s', $extension, implode(', ', $allowed)));
        }

        // A random suffix: two files stored within the same second (a
        // refused duplicate's evidence, two reports in one second) must not
        // overwrite each other — storeAs is a plain put.
        try {
            $path = $file->storeAs($directory, $basename.'-'.Str::lower(Str::random(6)).'.'.$extension, self::DISK);
        } catch (Throwable $e) {
            throw StockCountException::evidenceRejected($e->getMessage());
        }

        if (! is_string($path) || $path === '') {
            throw StockCountException::evidenceRejected('the disk returned no path');
        }

        return $path;
    }

    /** Delete a stored file (null-safe — the no-evidence case is not an error). */
    public static function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
