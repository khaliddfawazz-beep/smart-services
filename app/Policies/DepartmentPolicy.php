<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\User;

// Laravel 12 docs: https://laravel.com/docs/12.x/authorization#writing-policies
class DepartmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::DEPARTMENT_HEAD
            && $user->department_id !== null;
    }

    public function view(User $user, Department $department): bool
    {
        return $this->canAccessDepartment($user, $department);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Department $department): bool
    {
        return $this->canAccessDepartment($user, $department);
    }

    public function delete(User $user, Department $department): bool
    {
        return false;
    }

    public function restore(User $user, Department $department): bool
    {
        return false;
    }

    public function forceDelete(User $user, Department $department): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function canAccessDepartment(User $user, Department $department): bool
    {
        return $this->viewAny($user)
            && (int) $department->getKey() === (int) $user->department_id;
    }
}
