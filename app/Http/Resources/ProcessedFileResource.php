<?php

namespace App\Http\Resources;

use App\Models\ProcessedFile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProcessedFile
 */
class ProcessedFileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'file_uuid' => $this->file_uuid,
            'original_name' => $this->original_name,
            'thumbnail_url' => $this->previewMimeType() !== null
                ? route('files.thumbnail', $this->file_uuid)
                : null,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'error_message' => $this->error_message,
            'processed_at' => $this->processed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
