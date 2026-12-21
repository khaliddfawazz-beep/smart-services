<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#writing-resources
 */
class ServiceRequestListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'status' => $this->status->value,
            'department' => DepartmentResource::make($this->currentDepartment)->resolve($request),
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
