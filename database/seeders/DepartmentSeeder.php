<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $defaultPassword = env('DEPARTMENT_HEAD_PASSWORD', 'ChangeMe123!');

        $departments = [
            [
                'slug' => 'it_support',
                'name' => 'IT Support',
                'description' => 'Information technology support services: خدمات دعم تقنية المعلومات',
            ],
            [
                'slug' => 'maintenance_facilities',
                'name' => 'Maintenance & Facilities',
                'description' => 'Campus facilities and maintenance: خدمات صيانة مرافق الحرم',
            ],
            [
                'slug' => 'student_affairs',
                'name' => 'Student Affairs',
                'description' => 'Student administrative services: الخدمات الإدارية للطلاب',
            ],
        ];

        foreach ($departments as $data) {
            $department = Department::updateOrCreate(
                ['slug' => $data['slug']],
                [
                    'name' => $data['name'],
                    'description' => $data['description'],
                ],
            );

            $email = match ($data['name']) {
                'IT Support' => 'it.head@smart-services.local',
                'Maintenance & Facilities' => 'maintenance.head@smart-services.local',
                'Student Affairs' => 'student-affairs.head@smart-services.local',
                default => 'head@smart-services.local',
            };

            User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $data['name'].' Head',
                    'department_id' => $department->id,
                    'role' => UserRole::DEPARTMENT_HEAD->value,
                    'password' => Hash::make($defaultPassword),
                    'must_change_password' => true,
                ]
            );
        }
    }
}
