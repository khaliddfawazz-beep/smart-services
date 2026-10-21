<?php

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\User;
use Filament\Panel;

test('only department heads with a department can access the panel', function () {
    $panel = Panel::make()->id('admin')->path('admin');

    $student = new User([
        'role' => UserRole::STUDENT,
        'department_id' => 1,
    ]);

    $headWithoutDepartment = new User([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => null,
    ]);

    $headWithDepartment = new User([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => 1,
    ]);

    expect($student->canAccessPanel($panel))->toBeFalse()
        ->and($headWithoutDepartment->canAccessPanel($panel))->toBeFalse()
        ->and($headWithDepartment->canAccessPanel($panel))->toBeTrue();
});

test('a department head with a pending password reset is redirected to the password change page', function () {
    $department = Department::create(['name' => 'IT Support']);

    $user = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => true,
    ]);

    $this->actingAs($user)
        ->get('/admin')
        ->assertRedirect('/admin/change-password');
});
