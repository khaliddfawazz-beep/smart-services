<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @see https://laravel.com/docs/12.x/eloquent
 */
class KnowledgeSyncDocument extends Model
{
    protected $fillable = [
        'department_id',
        'dify_document_id',
        'last_hash',
        'last_batch_id',
        'status',
        'last_error',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
