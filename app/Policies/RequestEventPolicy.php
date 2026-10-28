<?php

namespace App\Policies;

use App\Models\RequestEvent;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class RequestEventPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->isDepartmentHead() && $user->department_id !== null;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, RequestEvent $requestEvent): bool
    {
        return $this->viewAny($user)
            && $requestEvent->request !== null
            && (int) $requestEvent->request->current_department_id === (int) $user->department_id;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, RequestEvent $requestEvent): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, RequestEvent $requestEvent): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, RequestEvent $requestEvent): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, RequestEvent $requestEvent): bool
    {
        return false;
    }
}
