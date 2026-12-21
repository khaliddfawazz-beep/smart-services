<?php

namespace App\Models;

use App\Enums\RoutingSource;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use Database\Factories\ServiceRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class ServiceRequest extends Model
{
    /** @use HasFactory<ServiceRequestFactory> */
    use HasFactory;

    protected $table = 'requests';

    protected $fillable = [
        'title',
        'description',
        'type',
        'priority',
        'category_id',
    ];

    protected function casts(): array
    {
        return [
            'type' => RequestType::class,
            'priority' => RequestPriority::class,
            'status' => RequestStatus::class,
            'routing_source' => RoutingSource::class,
            'student_id' => 'integer',
            'current_department_id' => 'integer',
            'ai_suggested_department_id' => 'integer',
            'ai_result_id' => 'integer',
            'category_id' => 'integer',
            'idempotency_payload_hash' => 'string',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'department_assigned_at' => 'datetime',
            'redirect_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ServiceRequest $request): void {
            $request->department_assigned_at ??= $request->created_at ?? now();
        });

        static::saving(function (ServiceRequest $request): void {
            if ($request->category_id === null) {
                return;
            }

            $validCategory = Category::query()
                ->active()
                ->whereKey($request->category_id)
                ->where('department_id', $request->current_department_id)
                ->exists();

            if (! $validCategory) {
                throw ValidationException::withMessages([
                    'category_id' => __('requests.validation.category_department'),
                ]);
            }
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function user(): BelongsTo
    {
        return $this->student();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function aiResult(): BelongsTo
    {
        return $this->belongsTo(AiResult::class, 'ai_result_id');
    }

    public function aiResults(): BelongsTo
    {
        return $this->aiResult();
    }

    public function currentDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'current_department_id');
    }

    public function suggestedDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'ai_suggested_department_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RequestEvent::class, 'request_id');
    }

    public function pendingUpload(): HasOne
    {
        return $this->hasOne(PendingUpload::class, 'path', 'attachment_path');
    }

    public function requestEvents(): HasMany
    {
        return $this->events();
    }

    public function scopeRedirected(Builder $query): Builder
    {
        return $query->where('redirect_count', '>', 0);
    }
}
