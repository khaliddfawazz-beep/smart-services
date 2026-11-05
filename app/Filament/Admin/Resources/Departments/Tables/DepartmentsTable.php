<?php

namespace App\Filament\Admin\Resources\Departments\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/overview.md#resource-tables
class DepartmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('departments.fields.name'))
                    ->searchable(),
                TextColumn::make('slug')
                    ->label(__('departments.fields.slug')),
                TextColumn::make('description')
                    ->label(__('departments.fields.description'))
                    ->limit(80),
            ])
            ->recordActions([EditAction::make()]);
    }
}
