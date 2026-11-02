<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Department;
use Illuminate\Database\Seeder;

/**
 * @see https://laravel.com/docs/12.x/seeding
 */
class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categoriesByDepartment = [
            'it_support' => [
                ['network', 'الشبكة', 'Network'],
                ['accounts', 'الحسابات', 'Accounts'],
                ['hardware', 'الأجهزة', 'Hardware'],
                ['printers', 'الطابعات', 'Printers'],
                ['software', 'البرمجيات', 'Software'],
                ['other', 'أخرى', 'Other'],
            ],
            'maintenance_facilities' => [
                ['electricity', 'الكهرباء', 'Electricity'],
                ['plumbing', 'السباكة', 'Plumbing'],
                ['hvac', 'التكييف والتهوية', 'HVAC'],
                ['furniture', 'الأثاث', 'Furniture'],
                ['cleaning', 'النظافة', 'Cleaning'],
                ['other', 'أخرى', 'Other'],
            ],
            'student_affairs' => [
                ['documents', 'الوثائق', 'Documents'],
                ['registration', 'التسجيل', 'Registration'],
                ['student_card', 'البطاقة الطلابية', 'Student Card'],
                ['schedules_exams', 'الجداول والامتحانات', 'Schedules & Exams'],
                ['other', 'أخرى', 'Other'],
            ],
        ];

        foreach ($categoriesByDepartment as $departmentSlug => $categories) {
            $department = Department::query()->where('slug', $departmentSlug)->firstOrFail();

            foreach ($categories as $sortOrder => [$key, $nameAr, $nameEn]) {
                Category::updateOrCreate(
                    [
                        'department_id' => $department->id,
                        'key' => $key,
                    ],
                    [
                        'name_ar' => $nameAr,
                        'name_en' => $nameEn,
                        'is_active' => true,
                        'sort_order' => $sortOrder,
                    ],
                );
            }
        }
    }
}
