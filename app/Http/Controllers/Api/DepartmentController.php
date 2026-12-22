<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DepartmentDirectoryResource;
use App\Models\Department;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#resource-collections
 */
class DepartmentController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return DepartmentDirectoryResource::collection(
            Department::query()->orderBy('id')->get(),
        );
    }
}
