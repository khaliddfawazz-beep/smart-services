<?php

namespace App\Filament\Admin\Resources\Requests\Schemas;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class RequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('title')->label(__('requests.fields.title')),
                TextEntry::make('student.name')->label(__('requests.fields.student')),
                TextEntry::make('type')
                    ->label(__('requests.fields.type'))
                    ->formatStateUsing(fn (?RequestType $state): string => $state?->getLabel() ?? __('requests.type.unclassified'))
                    ->badge(),
                TextEntry::make('priority')->label(__('requests.fields.priority'))->badge(),
                TextEntry::make('status')->label(__('requests.fields.status'))->badge(),
                TextEntry::make('currentDepartment.name')->label(__('requests.fields.current_department')),
                TextEntry::make('created_at')->label(__('requests.fields.created_at'))->dateTime(),
            ]);
    }
}