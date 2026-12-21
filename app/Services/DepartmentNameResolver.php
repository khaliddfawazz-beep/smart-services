<?php

namespace App\Services;

use App\Models\Department;
use Illuminate\Support\Facades\Lang;

/**
 * @see https://laravel.com/docs/12.x/localization#retrieving-translation-strings
 */
class DepartmentNameResolver
{
    /**
     * @return array{ar: string, en: string}
     */
    public function resolve(Department $department): array
    {
        $translationKey = 'departments.'.$department->slug;

        return [
            'ar' => Lang::has($translationKey, 'ar')
                ? Lang::get($translationKey, [], 'ar')
                : $department->name,
            'en' => Lang::has($translationKey, 'en')
                ? Lang::get($translationKey, [], 'en')
                : $department->name,
        ];
    }
}
