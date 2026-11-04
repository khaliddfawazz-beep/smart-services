<?php

namespace App\Filament\Admin\Resources\Requests\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class RequestForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->required()
                    ->maxLength(255),
                Select::make('type')
                    ->options([
                        'issue' => 'Issue',
                        'service_request' => 'Service Request',
                        'inquiry' => 'Inquiry',
                    ])
                    ->placeholder(__('requests.type.unclassified')),
                Select::make('priority')
                    ->options([
                        'low' => 'Low',
                        'medium' => 'Medium',
                        'high' => 'High',
                    ])
                    ->required(),
                Select::make('status')
                    ->options([
                        'new' => 'New',
                        'routed' => 'Routed',
                        'in_progress' => 'In Progress',
                        'resolved' => 'Resolved',
                        'closed' => 'Closed',
                    ])
                    ->disabled()
                    ->dehydrated(false)
                    ->required(),
                Textarea::make('description')
                    ->rows(4)
                    ->columnSpanFull(),
            ]);
    }
}
