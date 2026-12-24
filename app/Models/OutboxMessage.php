<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutboxMessage extends Model
{
    protected $fillable = [
        'message_uuid',
        'file_uuid',
        'payload',
        'published_at',
        'locked_until',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'published_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }
}
