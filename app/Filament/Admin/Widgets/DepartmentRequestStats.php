<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\RequestStatus;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Traits\ScopedToDepartment;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

// Filament v4 docs: https://filamentphp.com/docs/4.x/widgets/stats-overview.md
class DepartmentRequestStats extends StatsOverviewWidget
{
    use ScopedToDepartment;

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isDepartmentHead() && $user->department_id !== null;
    }

    protected function getStats(): array
    {
        $now = now(config('app.timezone'));
        $today = [$now->copy()->startOfDay(), $now->copy()->endOfDay()];
        $thisWeek = [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()];
        $requests = fn () => static::scopeForCurrentDepartment(ServiceRequest::query());

        return [
            Stat::make(__('dashboard.stats.total_requests'), $requests()->count()),
            Stat::make(
                __('dashboard.stats.new_today'),
                $requests()
                    ->where('status', RequestStatus::NEW->value)
                    ->whereBetween('created_at', $today)
                    ->count(),
            ),
            Stat::make(
                __('dashboard.stats.in_progress'),
                $requests()->where('status', RequestStatus::IN_PROGRESS->value)->count(),
            ),
            Stat::make(
                __('dashboard.stats.resolved_this_week'),
                $requests()
                    ->where('status', RequestStatus::RESOLVED->value)
                    ->whereBetween('resolved_at', $thisWeek)
                    ->count(),
            ),
        ];
    }
}
