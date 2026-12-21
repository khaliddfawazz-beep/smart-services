<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use DomainException;

class ChangeRequestStatus
{
    public function handle(ServiceRequest $serviceRequest, RequestStatus $newStatus, User $actor): ServiceRequest
    {
        $currentStatus = $serviceRequest->status instanceof RequestStatus
            ? $serviceRequest->status
            : RequestStatus::tryFrom((string) $serviceRequest->status);

        if (! $currentStatus) {
            throw new DomainException('The current request status is invalid.');
        }

        $allowedTargets = $currentStatus->allowedTransitions();

        if (! in_array($newStatus, $allowedTargets, true)) {
            throw new DomainException(
                "Invalid status transition from {$currentStatus->value} to {$newStatus->value}."
            );
        }

        return DB::transaction(function () use ($serviceRequest, $newStatus, $actor) {
            $previousStatus = $serviceRequest->status;

            $serviceRequest->forceFill([
                'status' => $newStatus,
                'resolved_at' => $newStatus === RequestStatus::RESOLVED ? now() : null,
                'closed_at' => $newStatus === RequestStatus::CLOSED ? now() : null,
            ])->save();

            RequestEvent::create([
                'request_id' => $serviceRequest->id,
                'event_type' => 'status_changed',
                'from_value' => $previousStatus instanceof RequestStatus ? $previousStatus->value : (string) $previousStatus,
                'to_value' => $newStatus->value,
                'actor_id' => $actor->id,
                'is_internal' => false,
            ]);

            return $serviceRequest->fresh();
        });
    }
}
