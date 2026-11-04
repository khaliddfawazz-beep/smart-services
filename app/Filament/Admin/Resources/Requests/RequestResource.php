<?php

namespace App\Filament\Admin\Resources\Requests;

use App\Filament\Admin\Resources\Requests\Pages\ListRequests;
use App\Filament\Admin\Resources\Requests\Pages\ViewRequest;
use App\Filament\Admin\Resources\Requests\RelationManagers\EventsRelationManager;
use App\Filament\Admin\Resources\Requests\Schemas\RequestForm;
use App\Filament\Admin\Resources\Requests\Schemas\RequestInfolist;
use App\Filament\Admin\Resources\Requests\Tables\RequestsTable;
use App\Models\ServiceRequest;
use App\Traits\ScopedToDepartment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RequestResource extends Resource
{
    use ScopedToDepartment;

    protected static ?string $model = ServiceRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return static::scopeForCurrentDepartment($query)->with([
            'student',
            'category',
            'aiResult.suggestedCategory',
            'aiResult.suggestedDepartment',
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return RequestForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return RequestInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RequestsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRequests::route('/'),
            'view' => ViewRequest::route('/{record}'),
        ];
    }
}
