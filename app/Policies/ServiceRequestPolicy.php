<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ServiceRequest;
use App\Models\User;

class ServiceRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role->value === UserRole::DEPARTMENT_HEAD->value
            && ! is_null($user->department_id);
    }

    public function view(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest);
    }

    public function update(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, ServiceRequest $serviceRequest): bool
    {
        return false;
    }

    public function restore(User $user, ServiceRequest $serviceRequest): bool
    {
        return false;
    }

    public function forceDelete(User $user, ServiceRequest $serviceRequest): bool
    {
        return false;
    }

    protected function canAccessDepartment(User $user, ServiceRequest $serviceRequest): bool
    {
        return $user->role->value === UserRole::DEPARTMENT_HEAD->value
            && ! is_null($user->department_id)
            && $serviceRequest->current_department_id === $user->department_id;
    }
}
