<?php

namespace App\Services;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Category;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * @see https://laravel.com/docs/12.x/database#database-transactions
 */
class UpdateClassification
{
    public function handle(
        ServiceRequest $serviceRequest,
        ?RequestType $type,
        ?int $categoryId,
        RequestPriority $priority,
        User $actor,
    ): ServiceRequest {
        $status = $serviceRequest->status instanceof RequestStatus
            ? $serviceRequest->status
            : RequestStatus::tryFrom((string) $serviceRequest->status);

        if (! $status || ! $status->allowsClassification()) {
            throw new DomainException(__('requests.classification.errors.status', [
                'status' => $status?->getLabel() ?? (string) $serviceRequest->status,
            ]));
        }

        if ($serviceRequest->type !== null && $type === null) {
            throw new DomainException(__('requests.classification.errors.type_cannot_be_cleared'));
        }

        Gate::forUser($actor)->authorize('classify', $serviceRequest);

        return DB::transaction(function () use ($serviceRequest, $type, $categoryId, $priority, $actor): ServiceRequest {
            if ($categoryId !== null) {
                $validCategory = Category::query()
                    ->active()
                    ->whereKey($categoryId)
                    ->where('department_id', $serviceRequest->current_department_id)
                    ->exists();

                if (! $validCategory) {
                    throw new DomainException(__('requests.classification.errors.invalid_category'));
                }
            }

            $changes = [];
            $attributes = [
                'type' => $type?->value,
                'category_id' => $categoryId,
                'priority' => $priority->value,
            ];

            foreach ($attributes as $field => $newValue) {
                $oldValue = $serviceRequest->getAttribute($field);
                $oldValue = $oldValue instanceof \BackedEnum ? $oldValue->value : $oldValue;

                if ($oldValue === $newValue) {
                    continue;
                }

                $changes[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }

            if ($changes === []) {
                return $serviceRequest;
            }

            $serviceRequest->forceFill($attributes)->save();

            RequestEvent::create([
                'request_id' => $serviceRequest->id,
                'event_type' => 'classification_changed',
                'actor_id' => $actor->id,
                'is_internal' => true,
                'metadata' => ['changes' => $changes],
            ]);

            return $serviceRequest->fresh();
        });
    }
}
