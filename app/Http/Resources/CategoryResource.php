<?php

namespace App\Http\Resources;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources#writing-resources
 */
class CategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Category $category */
        $category = $this->resource;

        return [
            'key' => $category->key,
            'name' => [
                'ar' => $category->name_ar,
                'en' => $category->name_en,
            ],
        ];
    }
}
