<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RedirectRequest
{
    public function handle(ServiceRequest $serviceRequest, int $newDepartmentId, string $reason, User $actor): ServiceRequest
    
    {
        $currentDepartmentId = (int) ($serviceRequest->current_department_id ?? 0);

        if ($newDepartmentId === $currentDepartmentId) {
            throw new InvalidArgumentException('The request cannot be redirected to the same department.');
        }

        return DB::transaction(function () use ($serviceRequest, $newDepartmentId, $reason, $actor) {
            $previousDepartmentId = $serviceRequest->current_department_id;

            $serviceRequest->update([
                'current_department_id' => $newDepartmentId,
                'status' => RequestStatus::REDIRECTED,
            ]);

            RequestEvent::create([
                'request_id' => $serviceRequest->id,
                'event_type' => 'redirected',
                'from_value' => $previousDepartmentId !== null ? (string) $previousDepartmentId : null,
                'to_value' => (string) $newDepartmentId,
                'reason' => $reason,
                'actor_id' => $actor->id,
            ]);

            return $serviceRequest->fresh();
        });
    }
}
