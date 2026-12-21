<?php

namespace App\Http\Resources;

use App\Models\Department;
use Illuminate\Http\Request;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#writing-resources
 */
class DepartmentDirectoryResource extends DepartmentResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Department $department */
        $department = $this->resource;

        return [
            ...parent::toArray($request),
            'description' => $department->description,
        ];
    }
}
