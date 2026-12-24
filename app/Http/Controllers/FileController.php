<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProcessedFileResource;
use App\Models\OutboxMessage;
use App\Models\ProcessedFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ProcessedFileResource::collection(
            ProcessedFile::query()->latest('id')->limit(50)->get()
        );
    }

    public function show(ProcessedFile $file): ProcessedFileResource
    {
        return new ProcessedFileResource($file);
    }

    public function download(ProcessedFile $file): JsonResponse
    {
        if ($file->status !== 'completed') {
            return response()->json([
                'message' => 'The file has not finished processing.',
            ], 409);
        }

        $expiresAt = now()->addMinutes(5);

        return response()->json([
            'download_url' => Storage::disk('s3')->temporaryUrl($file->processedPath(), $expiresAt),
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    public function retry(ProcessedFile $file): JsonResponse
    {
        $retriedFile = DB::transaction(function () use ($file): ?ProcessedFile {
            $lockedFile = ProcessedFile::whereKey($file->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedFile->status !== 'failed') {
                return null;
            }

            $lockedFile->update([
                'status' => 'pending',
                'processing_until' => null,
                'error_message' => null,
            ]);

            OutboxMessage::create([
                'message_uuid' => (string) Str::uuid(),
                'file_uuid' => $lockedFile->file_uuid,
                'payload' => [
                    'file_uuid' => $lockedFile->file_uuid,
                ],
            ]);

            return $lockedFile;
        });

        if ($retriedFile === null) {
            return response()->json([
                'message' => 'Only failed files can be retried.',
            ], 409);
        }

        return (new ProcessedFileResource($retriedFile))
            ->response()
            ->setStatusCode(202);
    }
}
