<?php

namespace App\Http\Controllers;

use App\Models\OutboxMessage;
use App\Models\ProcessedFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class FileUploadController extends Controller
{
    /**
     * Upload file and create an Outbox message.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        $key = $request->header('Idempotency-Key');

        if (!$key || !Str::isUuid($key)) {
            return response()->json([
                'message' => 'Valid Idempotency-Key required.',
            ], 422);
        }

        $uploadedFile = $request->file('file');

        $checksum = hash_file(
            'sha256',
            $uploadedFile->getRealPath()
        );

        $existing = ProcessedFile::where(
            'idempotency_key',
            $key
        )->first();

        if ($existing) {
            return $this->existingUploadResponse(
                $existing,
                $checksum
            );
        }

        $uuid = $key;
        $path = "uploads/{$uuid}/original";

        // Save the file to S3.
        $stored = Storage::disk('s3')->putFileAs(
            "uploads/{$uuid}",
            $uploadedFile,
            'original'
        );

        if (!$stored) {
            return response()->json([
                'message' => 'S3 upload failed.',
            ], 500);
        }

        try {
            $file = DB::transaction(function () use (
                $key,
                $uuid,
                $checksum,
                $uploadedFile,
                $path
            ) {
                $file = ProcessedFile::create([
                    'file_uuid' => $uuid,
                    'idempotency_key' => $key,
                    'file_checksum' => $checksum,
                    'original_name' => $uploadedFile->getClientOriginalName(),
                    's3_path' => $path,
                    'status' => 'pending',
                ]);

                OutboxMessage::create([
                    'message_uuid' => (string) Str::uuid(),
                    'file_uuid' => $uuid,
                    'payload' => [
                        'file_uuid' => $uuid,
                    ],
                ]);

                return $file;
            });

        } catch (\Illuminate\Database\QueryException $exception) {
            // Another concurrent request may have won.
            $existing = ProcessedFile::where(
                'idempotency_key',
                $key
            )->first();

            if ($existing) {
                return $this->existingUploadResponse(
                    $existing,
                    $checksum
                );
            }

            throw $exception;
        }

        return response()->json([
            'message' => 'File uploaded successfully.',
            'data' => $this->formatFile($file),
        ], 202);
    }

    /**
     * List uploaded files.
     */
    public function index(): JsonResponse
    {
        $files = ProcessedFile::latest()
            ->paginate(20);

        return response()->json([
            'data' => $files->getCollection()
                ->map(fn ($file) => $this->formatFile($file)),
            'meta' => [
                'current_page' => $files->currentPage(),
                'last_page' => $files->lastPage(),
                'total' => $files->total(),
            ],
        ]);
    }

    /**
     * Get individual file information.
     */
    public function show(string $uuid): JsonResponse
    {
        $file = ProcessedFile::where(
            'file_uuid',
            $uuid
        )->firstOrFail();

        return response()->json([
            'data' => $this->formatFile($file),
        ]);
    }

    /**
     * Generate a temporary download URL.
     */
    public function download(string $uuid): JsonResponse
    {
        $file = ProcessedFile::where(
            'file_uuid',
            $uuid
        )->firstOrFail();

        if (
            $file->status !== 'completed'
            || !$file->processed_path
        ) {
            return response()->json([
                'message' => 'Processed file is not available.',
            ], 409);
        }

        $disk = Storage::disk('s3');

        if (!$disk->exists($file->processed_path)) {
            return response()->json([
                'message' => 'Processed file not found in S3.',
            ], 404);
        }

        return response()->json([
            'download_url' => $disk->temporaryUrl(
                $file->processed_path,
                now()->addMinutes(10)
            ),
        ]);
    }

    /**
     * Retry failed file processing.
     */
    public function retry(string $uuid): JsonResponse
    {
        $created = DB::transaction(function () use ($uuid) {
            $file = ProcessedFile::where(
                'file_uuid',
                $uuid
            )->lockForUpdate()->firstOrFail();

            if ($file->status !== 'failed') {
                return false;
            }

            $file->update([
                'status' => 'pending',
                'error_message' => null,
                'processing_until' => null,
            ]);

            OutboxMessage::create([
                'message_uuid' => (string) Str::uuid(),
                'file_uuid' => $uuid,
                'payload' => [
                    'file_uuid' => $uuid,
                ],
            ]);

            return true;
        });

        if (!$created) {
            return response()->json([
                'message' => 'Only failed files can be retried.',
            ], 409);
        }

        return response()->json([
            'message' => 'File queued for retry.',
            'status' => 'pending',
        ], 202);
    }

    /**
     * Return a consistent API representation.
     */
    private function formatFile(ProcessedFile $file): array
    {
        return [
            'file_uuid' => $file->file_uuid,
            'original_name' => $file->original_name,
            'status' => $file->status,
            'attempts' => $file->attempts,
            'original_exists' => Storage::disk('s3')
                ->exists($file->s3_path),
            'processed_exists' => $file->processed_path
                ? Storage::disk('s3')->exists($file->processed_path)
                : false,
            'error_message' => $file->error_message,
            'created_at' => $file->created_at,
            'processed_at' => $file->processed_at,
        ];
    }

    private function existingUploadResponse(
        ProcessedFile $file,
        string $checksum
    ): JsonResponse {
        if ($file->file_checksum !== $checksum) {
            return response()->json([
                'message' => 'Idempotency key belongs to another file.',
            ], 409);
        }

        return response()->json([
            'message' => 'Upload request already exists.',
            'data' => $this->formatFile($file),
        ], 200);
    }
}
