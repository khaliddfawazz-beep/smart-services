<?php

namespace App\Models;

use App\Enums\KnowledgeArticleSyncStatus;
use App\Services\KnowledgeArticleLengthGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeArticle extends Model
{
    protected $hidden = [
        'source_note',
    ];

    protected $fillable = [
        'title',
        'category_id',
        'content',
        'source_note',
        'is_published',
    ];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'sync_status' => KnowledgeArticleSyncStatus::class,
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @see https://laravel.com/docs/12.x/eloquent#events-using-closures
     */
    protected static function booted(): void
    {
        static::saving(function (KnowledgeArticle $article): void {
            app(KnowledgeArticleLengthGuard::class)->validate(
                $article->getKey() ?? PHP_INT_MAX,
                (string) $article->title,
                (string) $article->content,
            );
        });
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
