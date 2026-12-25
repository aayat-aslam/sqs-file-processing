<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProcessedFileResource;
use App\Models\OutboxMessage;
use App\Models\ProcessedFile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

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

        if (! $key || ! Str::isUuid($key)) {
            return response()->json([
                'message' => 'Valid Idempotency-Key required.',
            ], 422);
        }

        $uploadedFile = $request->file('file');

        $checksum = hash_file('sha256', $uploadedFile->getRealPath());

        $existing = ProcessedFile::where('idempotency_key', $key)->first();

        if ($existing) {
            return $this->existingUploadResponse($existing, $checksum);
        }

        // Server-generated, so concurrent requests reusing a key never share an S3 object.
        $uuid = (string) Str::uuid();
        $path = "uploads/{$uuid}/original";

        // Save the file to S3. The s3 disk throws if the write fails.
        Storage::disk('s3')->putFileAs("uploads/{$uuid}", $uploadedFile, 'original');

        try {
            $file = DB::transaction(function () use ($key, $uuid, $checksum, $uploadedFile, $path): ProcessedFile {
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
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent request with the same key won the race; this object is unused.
            $this->deleteUploadedObject($path);

            $existing = ProcessedFile::where('idempotency_key', $key)->first();

            if ($existing) {
                return $this->existingUploadResponse($existing, $checksum);
            }

            throw $exception;
        } catch (Throwable $exception) {
            $this->deleteUploadedObject($path);

            throw $exception;
        }

        return response()->json([
            'message' => 'File uploaded successfully.',
            'data' => new ProcessedFileResource($file),
        ], 202);
    }

    /**
     * List uploaded files.
     */
    public function index(): AnonymousResourceCollection
    {
        $statusCounts = ProcessedFile::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return ProcessedFileResource::collection(
            ProcessedFile::query()->latest('id')->paginate(20)
        )->additional([
            'meta' => [
                'status_counts' => collect(['pending', 'processing', 'completed', 'failed'])
                    ->mapWithKeys(fn (string $status): array => [$status => (int) ($statusCounts[$status] ?? 0)]),
            ],
        ]);
    }

    /**
     * Get individual file information.
     */
    public function show(string $uuid): ProcessedFileResource
    {
        return new ProcessedFileResource(
            ProcessedFile::where('file_uuid', $uuid)->firstOrFail()
        );
    }

    /**
     * Generate a temporary download URL for the original uploaded file.
     */
    public function download(string $uuid): JsonResponse
    {
        $file = ProcessedFile::where('file_uuid', $uuid)->firstOrFail();

        if ($file->status !== 'completed') {
            return response()->json([
                'message' => 'Processed file is not available.',
            ], 409);
        }

        $disk = Storage::disk('s3');

        if (! $disk->exists($file->s3_path)) {
            return response()->json([
                'message' => 'Original file not found in S3.',
            ], 404);
        }

        // Header-safe version of the name the user uploaded.
        $filename = str_replace(['/', '\\', '%'], '_', $file->original_name) ?: 'download';

        // Signed with Content-Disposition: attachment, so the browser saves the
        // original file under its original name instead of displaying it.
        return response()->json([
            'download_url' => $disk->temporaryUrl($file->s3_path, now()->addMinutes(10), [
                'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    $filename,
                    Str::ascii($filename) ?: 'download',
                ),
            ]),
            'filename' => $filename,
        ]);
    }

    /**
     * Redirect to a short-lived signed S3 URL that shows the original image inline.
     *
     * The frontend uses this stable URL as the <img> src, so the list can refresh
     * without the image reloading every time a new signed URL is generated.
     */
    public function thumbnail(string $uuid): RedirectResponse|JsonResponse
    {
        $file = ProcessedFile::where('file_uuid', $uuid)->firstOrFail();

        $mimeType = $file->previewMimeType();

        if ($mimeType === null) {
            return response()->json([
                'message' => 'This file type has no thumbnail.',
            ], 404);
        }

        $expiresInSeconds = 600;

        $url = Storage::disk('s3')->temporaryUrl($file->s3_path, now()->addSeconds($expiresInSeconds), [
            'ResponseContentType' => $mimeType,
            'ResponseContentDisposition' => HeaderUtils::DISPOSITION_INLINE,
        ]);

        // Let the browser reuse the redirect until shortly before the signed URL expires.
        return redirect()->away($url)
            ->header('Cache-Control', 'private, max-age='.($expiresInSeconds - 60));
    }

    /**
     * Retry failed file processing.
     */
    public function retry(string $uuid): JsonResponse
    {
        $file = DB::transaction(function () use ($uuid): ?ProcessedFile {
            $file = ProcessedFile::where('file_uuid', $uuid)->lockForUpdate()->firstOrFail();

            if ($file->status !== 'failed') {
                return null;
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

            return $file;
        });

        if (! $file) {
            return response()->json([
                'message' => 'Only failed files can be retried.',
            ], 409);
        }

        return response()->json([
            'message' => 'File queued for retry.',
            'data' => new ProcessedFileResource($file),
        ], 202);
    }

    /**
     * Delete a file from S3 (original and processed output) and the database.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $deleted = DB::transaction(function () use ($uuid): bool {
            $file = ProcessedFile::where('file_uuid', $uuid)->lockForUpdate()->firstOrFail();

            // A worker holds the processing lease; deleting now would race with it.
            if (
                $file->status === 'processing'
                && $file->processing_until
                && $file->processing_until->isFuture()
            ) {
                return false;
            }

            // Delete from S3 first: if AWS fails, the s3 disk throws, the transaction
            // rolls back and the record is kept so the delete can be retried.
            Storage::disk('s3')->delete([
                $file->s3_path,
                $file->processedPath(),
            ]);

            OutboxMessage::where('file_uuid', $file->file_uuid)->delete();

            $file->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'The file is being processed. Try again in a moment.',
            ], 409);
        }

        return response()->json([
            'message' => 'File deleted successfully.',
        ]);
    }

    private function existingUploadResponse(ProcessedFile $file, string $checksum): JsonResponse
    {
        if (! hash_equals((string) $file->file_checksum, $checksum)) {
            return response()->json([
                'message' => 'Idempotency key belongs to another file.',
            ], 409);
        }

        return response()->json([
            'message' => 'Upload request already exists.',
            'data' => new ProcessedFileResource($file),
        ], 200);
    }

    /**
     * Best-effort cleanup of an S3 object that has no database record.
     */
    private function deleteUploadedObject(string $path): void
    {
        try {
            Storage::disk('s3')->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
