<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use DomainException;

class AddRequestNote
{
    public function handle(
        ServiceRequest $serviceRequest,
        User $actor,
        string $note,
        bool $isInternal = true,
        bool $confirmedPublic = false,
    ): RequestEvent
    {
        $status = $serviceRequest->status instanceof RequestStatus
            ? $serviceRequest->status
            : RequestStatus::tryFrom((string) $serviceRequest->status);

        if (! $status || ! $status->allowsNote()) {
            throw new DomainException('A note cannot be added to a closed request.');
        }

        Gate::forUser($actor)->authorize('addNote', $serviceRequest);

        if (! $isInternal && ! $confirmedPublic) {
            throw ValidationException::withMessages([
                'confirm_public_note' => __('requests.validation.public_note_confirmation'),
            ]);
        }

        return RequestEvent::create([
            'request_id' => $serviceRequest->id,
            'event_type' => 'note',
            'reason' => $note,
            'actor_id' => $actor->id,
            'is_internal' => $isInternal,
        ]);
    }
}
