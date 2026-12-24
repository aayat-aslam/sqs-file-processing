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
use Throwable;

class ProcessFileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;

    public int $backoff = 30;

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
            )->lockForUpdate()->firstOrFail();

            // Already processed: duplicate delivery.
            if ($file->status === 'completed') {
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
                'processing_until' => now()->addMinutes(3),
                'error_message' => null,
            ]);

            return $file;
        });

        if ($file === null) {
            Log::info('Duplicate file message skipped', [
                'file_uuid' => $this->fileUuid,
            ]);

            return;
        }

        if ($file === 'busy') {
            // Do not acknowledge while another worker may still be working.
            $this->release(30);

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
        // Read original file from S3.
        $contents = Storage::disk('s3')->get($file->s3_path);

        // Example processing: generate deterministic output.
        $processedPath = "processed/{$file->file_uuid}/result.txt";

        // Use the same output key for every retry.
        Storage::disk('s3')->put(
            $processedPath,
            'File processed successfully: ' . strlen($contents)
        );

        Log::info('File processing completed', [
            'file_uuid' => $file->file_uuid,
            'output_path' => $processedPath,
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
