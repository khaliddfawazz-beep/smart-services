<?php

use App\Models\Category;
use App\Models\Department;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Database\QueryException;

uses()->group('safety-net');

test('category localized name follows the application locale and falls back when empty', function () {
    $department = Department::create(['name' => 'IT Support']);
    $category = Category::create([
        'department_id' => $department->id,
        'key' => 'network',
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
    ]);
    $originalLocale = app()->getLocale();

    try {
        app()->setLocale('ar');
        expect($category->localized_name)->toBe('الشبكة')
            ->and($category->name)->toBe('الشبكة');

        $category->name_ar = '';
        expect($category->localized_name)->toBe('Network');

        app()->setLocale('en');
        expect($category->localized_name)->toBe('Network');
    } finally {
        app()->setLocale($originalLocale);
    }
});

test('department and category seeders are idempotent and keep other last', function () {
    $this->seed(DepartmentSeeder::class);
    $this->seed(CategorySeeder::class);
    $this->seed(DepartmentSeeder::class);
    $this->seed(CategorySeeder::class);

    expect(Department::query()->count())->toBe(3)
        ->and(Category::query()->count())->toBe(17);

    foreach (Department::query()->get() as $department) {
        $categories = $department->categories()->orderBy('sort_order')->get();

        expect($categories->last()?->key)->toBe('other');
    }
});

test('a department with categories cannot be deleted', function () {
    $department = Department::create(['name' => 'IT Support']);
    Category::create([
        'department_id' => $department->id,
        'key' => 'network',
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
    ]);

    expect(fn () => $department->delete())->toThrow(QueryException::class);
});
