<?php

namespace App\Filament\Admin\Resources\Departments\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/overview.md#resource-forms
class DepartmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('departments.fields.name'))
                    ->readOnly()
                    ->saved(false),
                TextInput::make('slug')
                    ->label(__('departments.fields.slug'))
                    ->readOnly()
                    ->saved(false),
                Textarea::make('description')
                    ->label(__('departments.fields.description'))
                    ->helperText(__('departments.fields.description_helper'))
                    ->maxLength(1000)
                    ->rows(5)
                    ->columnSpanFull(),
            ]);
    }
}
