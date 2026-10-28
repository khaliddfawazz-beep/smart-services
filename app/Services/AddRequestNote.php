<?php

namespace App\Services;

use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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
        Gate::forUser($actor)->authorize('update', $serviceRequest);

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
