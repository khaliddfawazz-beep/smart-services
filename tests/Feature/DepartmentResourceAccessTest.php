<?php

use App\Enums\UserRole;
use App\Filament\Admin\Resources\Departments\DepartmentResource;
use App\Filament\Admin\Resources\Departments\Pages\EditDepartment;
use App\Filament\Admin\Resources\Departments\Pages\ListDepartments;
use App\Models\Department;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses()->group('safety-net');

beforeEach(function () {
    $this->department = Department::create([
        'name' => 'IT Support',
        'description' => 'Original description',
    ]);
    $this->otherDepartment = Department::create([
        'name' => 'Student Affairs',
        'description' => 'Other description',
    ]);
    $this->head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->department->id,
        'must_change_password' => false,
    ]);
    $this->otherHead = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->otherDepartment->id,
        'must_change_password' => false,
    ]);

    Filament::setCurrentPanel('admin');
});

test('a department head can edit only their own department description', function () {
    expect(Gate::forUser($this->head)->allows('viewAny', Department::class))->toBeTrue()
        ->and(Gate::forUser($this->head)->allows('view', $this->department))->toBeTrue()
        ->and(Gate::forUser($this->head)->allows('update', $this->department))->toBeTrue()
        ->and(Gate::forUser($this->head)->allows('update', $this->otherDepartment))->toBeFalse();

    $this->actingAs($this->head);

    Livewire::test(ListDepartments::class)
        ->assertCanSeeTableRecords([$this->department])
        ->assertCanNotSeeTableRecords([$this->otherDepartment]);

    Livewire::test(EditDepartment::class, ['record' => $this->department->getRouteKey()])
        ->fillForm(['description' => 'Updated handling description'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->department->fresh()->description)->toBe('Updated handling description');
});

test('forged name and slug form values cannot change a department', function () {
    $this->actingAs($this->head);

    Livewire::test(EditDepartment::class, ['record' => $this->department->getRouteKey()])
        ->fillForm([
            'name' => 'Forged department name',
            'slug' => 'forged_slug',
            'description' => 'Allowed description change',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $department = $this->department->fresh();

    expect($department->name)->toBe('IT Support')
        ->and($department->slug)->toBe('it_support')
        ->and($department->description)->toBe('Allowed description change');
});

test('department description is limited to 1000 characters', function () {
    $this->actingAs($this->head);

    Livewire::test(EditDepartment::class, ['record' => $this->department->getRouteKey()])
        ->fillForm(['description' => str_repeat('x', 1001)])
        ->call('save')
        ->assertHasFormErrors(['description']);

    expect($this->department->fresh()->description)->toBe('Original description');
});

test('a department head cannot open another department edit page', function () {
    $response = $this->actingAs($this->head)
        ->get(DepartmentResource::getUrl('edit', ['record' => $this->otherDepartment]));

    expect($response->status())->toBeIn([403, 404]);
});

test('department creation and deletion are denied', function () {
    expect(Gate::forUser($this->head)->allows('create', Department::class))->toBeFalse()
        ->and(Gate::forUser($this->head)->allows('delete', $this->department))->toBeFalse()
        ->and(Gate::forUser($this->head)->allows('restore', $this->department))->toBeFalse()
        ->and(Gate::forUser($this->head)->allows('forceDelete', $this->department))->toBeFalse()
        ->and(array_keys(DepartmentResource::getPages()))->not->toContain('create');

    $this->actingAs($this->head);

    Livewire::test(EditDepartment::class, ['record' => $this->department->getRouteKey()])
        ->assertActionDoesNotExist('delete');
});
