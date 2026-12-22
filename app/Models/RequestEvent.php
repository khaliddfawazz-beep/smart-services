<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use LogicException;

class RequestEvent extends Model
{
    protected $table = 'request_events';

    protected $fillable = [
        'request_id',
        'event_type',
        'from_value',
        'to_value',
        'reason',
        'actor_id',
        'is_internal',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Request events are immutable.'));
        static::deleting(fn () => throw new LogicException('Request events are immutable.'));
    }

    public function scopeForCurrentDepartment(Builder $query): Builder
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->isDepartmentHead() || ! $user->department_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('request', fn (Builder $requestQuery): Builder => $requestQuery->where('current_department_id', $user->department_id)
        );
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'request_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function fromDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'from_value');
    }

    public function toDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'to_value');
    }
}
