<?php

namespace App\Http\Resources;

use App\Enums\RequestPriority;
use App\Enums\RequestType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#writing-resources
 */
class ServiceRequestDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'location' => $this->location,
            'status' => $this->status->value,
            'department' => DepartmentResource::make($this->currentDepartment)->resolve($request),
            'suggested_department' => $this->suggestedDepartment === null
                ? null
                : DepartmentResource::make($this->suggestedDepartment)->resolve($request),
            'type' => $this->type instanceof RequestType ? $this->type->value : null,
            'category' => $this->category === null
                ? null
                : CategoryResource::make($this->category)->resolve($request),
            'attachment' => $this->pendingUpload === null
                ? null
                : [
                    'mime' => $this->pendingUpload->mime,
                    'size' => $this->pendingUpload->size,
                ],
            'priority' => $this->priority instanceof RequestPriority ? $this->priority->value : null,
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
            'redirect_count' => $this->redirect_count,
            'timeline' => RequestTimelineEventResource::collection($this->events),
        ];
    }
}
