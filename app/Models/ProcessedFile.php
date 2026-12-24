<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcessedFile extends Model
{
    protected $fillable = [
        'file_uuid',
        'original_name',
        's3_path',
        'status',
        'attempts',
        'processed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
            'processing_until' => 'datetime',
        ];
    }
}
