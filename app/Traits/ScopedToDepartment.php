<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

trait ScopedToDepartment
{
    public static function scopeForCurrentDepartment(Builder $query, string $departmentColumn = 'current_department_id'): Builder
    {
        $user = Auth::user();

        if (! $user || ! $user->department_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($query->getModel()->qualifyColumn($departmentColumn), $user->department_id);
    }
}
