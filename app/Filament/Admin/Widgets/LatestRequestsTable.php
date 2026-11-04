<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\Requests\RequestResource;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Traits\ScopedToDepartment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Auth;

// Filament v4 docs: https://filamentphp.com/docs/4.x/widgets/overview.md#table-widgets
class LatestRequestsTable extends TableWidget
{
    use ScopedToDepartment;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isDepartmentHead() && $user->department_id !== null;
    }

    public function table(Table $table): Table
    {
        $requests = static::scopeForCurrentDepartment(ServiceRequest::query())
            ->orderByDesc('department_assigned_at')
            ->limit(5);

        return $table
            ->heading(__('dashboard.latest_requests'))
            ->query($requests)
            ->columns([
                TextColumn::make('id')->label(__('requests.fields.id')),
                TextColumn::make('title')->label(__('requests.fields.title')),
                TextColumn::make('status')->label(__('requests.fields.status'))->badge(),
                TextColumn::make('department_assigned_at')
                    ->label(__('requests.fields.received'))
                    ->dateTime(timezone: config('app.timezone')),
            ])
            ->recordUrl(fn (ServiceRequest $record): string => RequestResource::getUrl('view', ['record' => $record]))
            ->paginated(false);
    }
}
