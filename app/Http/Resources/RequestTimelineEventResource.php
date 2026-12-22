<?php

namespace App\Http\Resources;

use App\Models\RequestEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#writing-resources
 */
class RequestTimelineEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RequestEvent $event */
        $event = $this->resource;
        $result = ['type' => $event->event_type];

        $result = match ($event->event_type) {
            'created' => $result,
            'status_changed' => [...$result, 'to_status' => $event->to_value],
            'redirected' => [
                ...$result,
                'from_department' => $event->fromDepartment === null
                    ? null
                    : DepartmentResource::make($event->fromDepartment)->resolve($request),
                'to_department' => $event->toDepartment === null
                    ? null
                    : DepartmentResource::make($event->toDepartment)->resolve($request),
            ],
            'note' => [...$result, 'message' => $event->reason],
            default => $result,
        };

        $result['created_at'] = $event->created_at->toISOString();

        return $result;
    }
}
