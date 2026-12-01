<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocRequirement extends Model
{
    protected $fillable = [
        'company',
        'business_type',
        'code',
        'package',
        'request_name',
        'position',
        'request_date',
        'salesperson',
        'usage',
        'important',
        'requirement_summary',
        'impact_of_requirement',
        'purpose',
        'proposed_solution',
        'prepared_by_name',
        'prepared_by_date',
        'confirmed_by_name',
        'confirmed_by_date',
        'checked_by_name',
        'checked_by_date',
        'approved_by_name',
        'approved_by_date',
        'status',
    ];

    protected $attributes = [
        'usage' => 'daily',
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'request_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
