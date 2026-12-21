<?php

namespace App\Policies;

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Models\ServiceRequest;
use App\Models\User;

class ServiceRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::STUDENT
            || ($user->role === UserRole::DEPARTMENT_HEAD && ! is_null($user->department_id));
    }

    public function view(User $user, ServiceRequest $serviceRequest): bool
    {
        if ($user->role === UserRole::STUDENT) {
            return $serviceRequest->student_id === $user->id;
        }

        return $this->canAccessDepartment($user, $serviceRequest);
    }

    public function viewAttachment(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest);
    }

    public function update(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest);
    }

    public function changeStatus(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest)
            && $this->status($serviceRequest)?->allowsStatusChange() === true;
    }

    public function redirect(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest)
            && $this->status($serviceRequest)?->allowsRedirect() === true;
    }

    public function addNote(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest)
            && $this->status($serviceRequest)?->allowsNote() === true;
    }

    public function classify(User $user, ServiceRequest $serviceRequest): bool
    {
        return $this->canAccessDepartment($user, $serviceRequest)
            && $this->status($serviceRequest)?->allowsClassification() === true;
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::STUDENT;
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

    protected function status(ServiceRequest $serviceRequest): ?RequestStatus
    {
        return $serviceRequest->status instanceof RequestStatus
            ? $serviceRequest->status
            : RequestStatus::tryFrom((string) $serviceRequest->status);
    }
}
