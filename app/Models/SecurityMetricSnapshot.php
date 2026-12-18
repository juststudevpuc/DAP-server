<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityMetricSnapshot extends Model
{
    protected $fillable = [
        'window_start',
        'window_minutes',
        'total_requests',
        'failed_logins',
        'rate_limited_429',
        'blocked_probes',
        'server_5xx',
        'active_sessions',
        'health_score',
        'status_label',
    ];

    protected function casts(): array
    {
        return [
            'window_start' => 'datetime',
            'window_minutes' => 'integer',
            'total_requests' => 'integer',
            'failed_logins' => 'integer',
            'rate_limited_429' => 'integer',
            'blocked_probes' => 'integer',
            'server_5xx' => 'integer',
            'active_sessions' => 'integer',
            'health_score' => 'integer',
        ];
    }
}
