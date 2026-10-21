<?php

namespace App\Filament\Admin\Resources\Requests\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'requestEvents';

    protected static ?string $title = 'سجل الطلب';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return 'سجل الطلب';
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('سجل الطلب')
            ->recordTitleAttribute('event_type')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('الوقت')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('event_type')
                    ->label('الإجراء')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'status_changed' => 'info',
                        'redirected' => 'danger',
                        'note' => 'warning',
                        'created' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('actor.name')
                    ->label('بواسطة')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('from_value')
                    ->label('من - إلى')
                    ->formatStateUsing(function ($state, $record) {
                        $from = $record->from_value ?? '-';
                        $to = $record->to_value ?? '-';

                        return $from . ' → ' . $to;
                    }),
                TextColumn::make('reason')
                    ->label('السبب / الملاحظة')
                    ->wrap(),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    public function isReadOnly(): bool
    {
        return true;
    }
}
