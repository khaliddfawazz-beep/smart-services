<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $fillable = [
        'key',
        'department_id',
        'name_ar',
        'name_en',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function getLocalizedNameAttribute(): string
    {
        $primaryName = app()->getLocale() === 'ar' ? $this->name_ar : $this->name_en;
        $fallbackName = app()->getLocale() === 'ar' ? $this->name_en : $this->name_ar;

        return filled($primaryName) ? $primaryName : (string) $fallbackName;
    }

    public function getNameAttribute(): string
    {
        return $this->localized_name;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function knowledgeArticles(): HasMany
    {
        return $this->hasMany(KnowledgeArticle::class);
    }
}
