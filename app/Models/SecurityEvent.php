<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityEvent extends Model
{
    protected $fillable = [
        'user_id',
        'event_type',
        'severity',
        'email',
        'ip_address',
        'source_ip',
        'country_code',
        'target_path',
        'method',
        'status_code',
        'action_taken',
        'occurred_at',
        'user_agent',
        'device_type',
        'browser',
        'operating_system',
        'description',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'status_code' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            if ($event->occurred_at === null) {
                $event->occurred_at = now();
            }

            // Keep the legacy ip_address column and the dashboard source_ip
            // column in sync for both legacy and newer event writers.
            if ($event->source_ip === null && $event->ip_address !== null) {
                $event->source_ip = $event->ip_address;
            }
            if ($event->ip_address === null && $event->source_ip !== null) {
                $event->ip_address = $event->source_ip;
            }
            if ($event->action_taken === null) {
                $event->action_taken = 'logged';
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
