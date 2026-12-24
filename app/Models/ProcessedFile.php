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
     * The deterministic S3 key of the processed output for this file.
     */
    public function processedPath(): string
    {
        return "processed/{$this->file_uuid}/result.txt";
    }
}
