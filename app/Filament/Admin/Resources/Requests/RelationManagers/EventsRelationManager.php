<?php

namespace App\Filament\Admin\Resources\Requests\RelationManagers;

use App\Models\RequestEvent;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'requestEvents';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('requests.events.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('requests.events.title'))
            ->recordTitleAttribute('event_type')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('requests.events.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('event_type')
                    ->label(__('requests.events.type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('requests.events.types.' . $state))
                    ->color(fn (string $state): string => match ($state) {
                        'status_changed' => 'info',
                        'redirected' => 'danger',
                        'note' => 'warning',
                        'created' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('actor.name')
                    ->label(__('requests.events.actor'))
                    ->sortable()
                    ->searchable(),
                TextColumn::make('from_value')
                    ->label(__('requests.events.department_change'))
                    ->formatStateUsing(function ($state, $record) {
                        $from = $record->from_value ?? '-';
                        $to = $record->to_value ?? '-';

                        return $from . ' → ' . $to;
                    }),
                TextColumn::make('reason')
                    ->label(__('requests.events.reason'))
                    ->wrap(),
                TextColumn::make('is_internal')
                    ->label(__('requests.events.visibility'))
                    ->state(fn (RequestEvent $record): ?bool => $record->event_type === 'note' ? $record->is_internal : null)
                    ->formatStateUsing(fn (?bool $state): ?string => $state === null
                        ? null
                        : __($state ? 'requests.notes.internal' : 'requests.notes.visible_to_student'))
                    ->badge()
                    ->color(fn (?bool $state): string => $state === false ? 'success' : 'warning'),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    public function isReadOnly(): bool
    {
        return true;
    }
}
