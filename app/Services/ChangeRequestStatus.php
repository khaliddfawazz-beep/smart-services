<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ChangeRequestStatus
{
    /**
     * @var array<string, array<string>>
     */
    public const VALID_TRANSITIONS = [
        'new' => ['routed', 'in_progress'],
        'routed' => ['in_progress', 'resolved', 'routed'],
        'in_progress' => ['resolved', 'closed'],
        'resolved' => ['closed'],
    ];

    public function handle(ServiceRequest $serviceRequest, RequestStatus $newStatus, User $actor): ServiceRequest
    {
        $currentStatus = $serviceRequest->status instanceof RequestStatus
            ? $serviceRequest->status
            : RequestStatus::tryFrom((string) $serviceRequest->status);

        if (! $currentStatus) {
            throw new InvalidArgumentException('The current request status is invalid.');
        }

        $allowedTargets = self::VALID_TRANSITIONS[$currentStatus->value] ?? [];

        if (! in_array($newStatus->value, $allowedTargets, true)) {
            throw new InvalidArgumentException(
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
            ]);

            return $serviceRequest->fresh();
        });
    }
}
