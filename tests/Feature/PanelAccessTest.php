<?php

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\User;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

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

test('a department head can access the built-in Filament profile page after first-login setup', function () {
    $department = Department::create(['name' => 'IT Support']);

    $user = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);

    $this->actingAs($user)
        ->get('/admin/profile')
        ->assertSuccessful();
});

test('a department head can change their password through the built-in profile page', function () {
    $department = Department::create(['name' => 'IT Support']);

    $user = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);

    $this->actingAs($user);
    Filament::setCurrentPanel('admin');

    Livewire::test(EditProfile::class)
        ->set('data.password', 'CampusSecure2026!')
        ->set('data.passwordConfirmation', 'CampusSecure2026!')
        ->set('data.currentPassword', 'password')
        ->call('save')
        ->assertHasNoErrors();

    expect(Hash::check('CampusSecure2026!', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->must_change_password)->toBeFalse();
});
