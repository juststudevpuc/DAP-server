<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiMessage extends Model
{
    protected $fillable = [
        'ai_session_id',
        'role',
        'content',
        'report',
        'attachments',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'report' => 'array',
            'attachments' => 'array',
            'metadata' => 'array',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiSession::class, 'ai_session_id');
    }
}
