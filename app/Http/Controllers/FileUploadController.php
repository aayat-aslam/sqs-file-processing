<?php

namespace App\Http\Controllers;

use App\Models\OutboxMessage;
use App\Models\ProcessedFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class FileUploadController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        $uploadedFile = $request->file('file');

        $fileUuid = (string) Str::uuid();

        // Deterministic S3 path.
        $s3Path = "uploads/{$fileUuid}/original";

        // Step 1: Upload to S3.
        Storage::disk('s3')->putFileAs(
            "uploads/{$fileUuid}",
            $uploadedFile,
            'original'
        );

        try {
            // Step 2: Save file and outbox message atomically.
            $file = DB::transaction(function () use (
                $fileUuid,
                $s3Path,
                $uploadedFile
            ) {
                $file = ProcessedFile::create([
                    'file_uuid' => $fileUuid,
                    'original_name' => $uploadedFile->getClientOriginalName(),
                    's3_path' => $s3Path,
                    'status' => 'pending',
                ]);

                OutboxMessage::create([
                    'message_uuid' => (string) Str::uuid(),
                    'file_uuid' => $fileUuid,
                    'payload' => [
                        'file_uuid' => $fileUuid,
                    ],
                ]);

                return $file;
            });
        } catch (Throwable $exception) {
            // Best-effort cleanup of the S3 object.
            Storage::disk('s3')->delete($s3Path);

            throw $exception;
        }

        return response()->json([
            'message' => 'File uploaded successfully.',
            'file_uuid' => $file->file_uuid,
            'status' => $file->status,
        ], 202);
    }
}
