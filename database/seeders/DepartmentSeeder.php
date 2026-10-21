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
            'IT Support',
            'Maintenance & Facilities',
            'Student Affairs',
        ];

        foreach ($departments as $index => $name) {
            $department = Department::firstOrCreate(['name' => $name]);

            $email = match ($name) {
                'IT Support' => 'it.head@smart-services.local',
                'Maintenance & Facilities' => 'maintenance.head@smart-services.local',
                'Student Affairs' => 'student-affairs.head@smart-services.local',
                default => 'head@smart-services.local',
            };

            User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name . ' Head',
                    'department_id' => $department->id,
                    'role' => UserRole::DEPARTMENT_HEAD->value,
                    'password' => Hash::make($defaultPassword),
                    'must_change_password' => true,
                ]
            );
        }
    }
}
