<?php

namespace App\Jobs;

use App\Models\ProcessedFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessFileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;

    public int $backoff = 30;

    /**
     * How long a worker owns a file once it claims it.
     *
     * Longer than $timeout so a running worker never loses its lease, and
     * shorter than the queue's retry_after (180s) / SQS visibility timeout so
     * a redelivered message from a crashed worker finds the lease expired.
     */
    public const LEASE_SECONDS = 150;

    public function __construct(
        public string $fileUuid
    ) {}

    public function handle(): void
    {
        // Step 1: Atomically claim the file.
        $file = DB::transaction(function () {
            $file = ProcessedFile::where(
                'file_uuid',
                $this->fileUuid
            )->lockForUpdate()->first();

            // Deleted by the user, or already processed (duplicate delivery).
            if ($file === null || $file->status === 'completed') {
                return null;
            }

            // Another worker has an active processing lease.
            if (
                $file->status === 'processing'
                && $file->processing_until
                && $file->processing_until->isFuture()
            ) {
                return 'busy';
            }

            $file->update([
                'status' => 'processing',
                'attempts' => $file->attempts + 1,
                'processing_until' => now()->addSeconds(self::LEASE_SECONDS),
                'error_message' => null,
            ]);

            return $file;
        });

        if ($file === null) {
            Log::info('File message skipped: file deleted or already completed', [
                'file_uuid' => $this->fileUuid,
            ]);

            return;
        }

        if ($file === 'busy') {
            // Another worker holds the lease. Drop this duplicate delivery: if that
            // worker dies, its own message is redelivered after the lease expires.
            // Releasing here would burn attempts and could mark the file failed
            // while it is still being processed.
            Log::info('Duplicate file message skipped while another worker holds the lease', [
                'file_uuid' => $this->fileUuid,
            ]);

            return;
        }

        try {
            // Step 2: Perform actual file processing.
            $this->processFile($file);

            // Step 3: Mark processing completed.
            DB::transaction(function () {
                $file = ProcessedFile::where(
                    'file_uuid',
                    $this->fileUuid
                )->lockForUpdate()->firstOrFail();

                $file->update([
                    'status' => 'completed',
                    'processed_at' => now(),
                    'processing_until' => null,
                    'error_message' => null,
                ]);
            });

        } catch (Throwable $exception) {
            DB::transaction(function () use ($exception) {
                $file = ProcessedFile::where(
                    'file_uuid',
                    $this->fileUuid
                )->lockForUpdate()->first();

                if ($file && $file->status !== 'completed') {
                    $file->update([
                        'status' => 'pending',
                        'processing_until' => null,
                        'error_message' => $exception->getMessage(),
                    ]);
                }
            });

            throw $exception;
        }
    }

    private function processFile(ProcessedFile $file): void
    {
        $disk = Storage::disk('s3');

        if (! $disk->exists($file->s3_path)) {
            throw new RuntimeException('Original S3 file not found.');
        }

        $contents = $disk->get($file->s3_path);

        // Example processing: deterministic output, so every retry writes the same key.
        // The s3 disk throws if the write fails.
        $disk->put(
            $file->processedPath(),
            'Processed successfully. Size: '.strlen($contents)
        );

        Log::info('File processing completed', [
            'file_uuid' => $file->file_uuid,
            'output_path' => $file->processedPath(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        ProcessedFile::where('file_uuid', $this->fileUuid)
            ->where('status', '!=', 'completed')
            ->update([
                'status' => 'failed',
                'processing_until' => null,
                'error_message' => $exception?->getMessage()
                    ?? 'Unknown processing error',
            ]);

        Log::critical('File processing permanently failed', [
            'file_uuid' => $this->fileUuid,
            'error' => $exception?->getMessage(),
        ]);
    }
}
