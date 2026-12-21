<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @see https://laravel.com/docs/12.x/eloquent
 */
class PendingUpload extends Model
{
    protected $fillable = [
        'student_id',
        'path',
        'mime',
        'size',
        'expires_at',
        'claimed_at',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'student_id' => 'integer',
            'size' => 'integer',
            'expires_at' => 'datetime',
            'claimed_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
