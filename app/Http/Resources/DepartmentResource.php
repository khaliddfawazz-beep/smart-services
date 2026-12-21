<?php

namespace App\Http\Resources;

use App\Models\Department;
use App\Services\DepartmentNameResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#writing-resources
 */
class DepartmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Department $department */
        $department = $this->resource;

        return [
            'id' => $department->id,
            'slug' => $department->slug,
            'name' => app(DepartmentNameResolver::class)->resolve($department),
        ];
    }
}
