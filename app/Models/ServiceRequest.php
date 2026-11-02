<?php

namespace App\Models;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceRequest extends Model
{
    protected $table = 'requests';

    protected $fillable = [
        'title',
        'description',
        'type',
        'priority',
        'status',
        'current_department_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'type' => RequestType::class,
            'priority' => RequestPriority::class,
            'status' => RequestStatus::class,
            'current_department_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function currentDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'current_department_id');
    }

    public function requestEvents(): HasMany
    {
        return $this->hasMany(RequestEvent::class, 'request_id');
    }

    public function aiResult(): BelongsTo
    {
        return $this->belongsTo(AiResult::class, 'ai_result_id');
    }

    public function aiResults(): BelongsTo
    {
        return $this->aiResult();
    }
}
