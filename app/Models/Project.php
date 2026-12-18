<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    protected $fillable = [
        'name',
        'company_name',
        'description',
        'architecture',
        'stack',
        'context',
        'owner_id',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_user')->withTimestamps();
    }

    public function policyChunks(): HasMany
    {
        return $this->hasMany(PolicyChunk::class);
    }

    public function aiSessions(): HasMany
    {
        return $this->hasMany(AiSession::class);
    }

    public function toContextArray(): array
    {
        return array_filter([
            'project_id' => $this->id,
            'name' => $this->name,
            'company_name' => $this->company_name,
            'description' => $this->description,
            'architecture' => $this->architecture,
            'stack' => $this->stack,
            'context' => $this->context,
        ], static fn ($value): bool => $value !== null && $value !== '' && $value !== []);
    }
}
