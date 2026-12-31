<?php

namespace App\Services;

use App\Models\CashPayment;
use App\Rules\PassportScanFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * An expense payment's optional bill copy (user, 2026-12-24): one JPG, PNG or
 * PDF of at most 5 MB on the private disk (never served by the web server),
 * under a random name. Like an owner loan bill's copy (App\Services\OwnerLoans).
 */
class ExpenseBillCopies
{
    /** The private disk (storage/app/private). */
    public const DISK = 'local';

    /** Folder of the copies on that disk. */
    public const FOLDER = 'expense-bills';

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    public function exists(CashPayment $payment): bool
    {
        return $payment->bill_copy_path !== null && $this->disk()->exists($payment->bill_copy_path);
    }

    /**
     * Save the copy (replacing any earlier one).
     */
    public function attach(CashPayment $payment, UploadedFile $copy): CashPayment
    {
        $mime = PassportScanFile::realMime($copy);
        $extension = PassportScanFile::TYPES[$mime][0] ?? throw new RuntimeException('Unsupported bill copy type.');
        $path = self::FOLDER.'/'.Str::uuid().".{$extension}";
        if ($this->disk()->putFileAs(dirname($path), $copy, basename($path)) === false) {
            throw new RuntimeException('The bill copy could not be saved.');
        }

        $oldPath = $payment->bill_copy_path;
        try {
            $payment->forceFill([
                'bill_copy_path' => $path,
                'bill_copy_original_name' => Str::limit($copy->getClientOriginalName(), 250, ''),
                'bill_copy_mime' => $mime,
                'bill_copy_size' => $copy->getSize(),
            ])->save();
        } catch (\Throwable $e) {
            $this->disk()->delete($path);
            throw $e;
        }

        if ($oldPath !== null && $oldPath !== $path) {
            $this->disk()->delete($oldPath);
        }

        return $payment;
    }

    /**
     * Remove the copy, if any.
     */
    public function remove(CashPayment $payment): CashPayment
    {
        $path = $payment->bill_copy_path;
        if ($path === null) {
            return $payment;
        }
        $payment->forceFill([
            'bill_copy_path' => null,
            'bill_copy_original_name' => null,
            'bill_copy_mime' => null,
            'bill_copy_size' => null,
        ])->save();
        $this->disk()->delete($path);

        return $payment;
    }

    /**
     * Delete the file of a payment that is being deleted.
     */
    public function forget(?string $path): void
    {
        if ($path !== null) {
            $this->disk()->delete($path);
        }
    }
}
