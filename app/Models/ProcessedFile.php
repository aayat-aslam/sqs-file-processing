<?php

namespace App\Models;

use Database\Factories\ProcessedFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProcessedFile extends Model
{
    /** @use HasFactory<ProcessedFileFactory> */
    use HasFactory;

    protected $fillable = [
        'file_uuid',
        'idempotency_key',
        'file_checksum',
        'original_name',
        's3_path',
        'status',
        'attempts',
        'processing_until',
        'processed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'processed_at' => 'datetime',
            'processing_until' => 'datetime',
        ];
    }

    /**
     * Image types a browser can render as a thumbnail, by file extension.
     *
     * @var array<string, string>
     */
    public const PREVIEWABLE_IMAGE_TYPES = [
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'gif' => 'image/gif',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
    ];

    /**
     * The image MIME type to serve the original as, or null if it cannot be previewed.
     */
    public function previewMimeType(): ?string
    {
        $extension = strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));

        return self::PREVIEWABLE_IMAGE_TYPES[$extension] ?? null;
    }

    /**
     * The deterministic S3 key of the processed output for this file.
     */
    public function processedPath(): string
    {
        return "processed/{$this->file_uuid}/result.txt";
    }
}
