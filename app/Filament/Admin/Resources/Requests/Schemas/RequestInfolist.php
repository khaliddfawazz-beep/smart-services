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
                TextEntry::make('title'),
                TextEntry::make('user.name')->label('Student'),
                TextEntry::make('type')
                    ->badge()
                    ->color(fn (RequestType $state): string => match ($state) {
                        RequestType::ISSUE => 'danger',
                        RequestType::SERVICE_REQUEST => 'info',
                        RequestType::INQUIRY => 'gray',
                    }),
                TextEntry::make('priority')
                    ->badge()
                    ->color(fn (RequestPriority $state): string => match ($state) {
                        RequestPriority::LOW => 'gray',
                        RequestPriority::MEDIUM => 'warning',
                        RequestPriority::HIGH => 'danger',
                    }),
                TextEntry::make('status')
                    ->badge()
                    ->color(fn (RequestStatus $state): string => match ($state) {
                        RequestStatus::NEW => 'info',
                        RequestStatus::ROUTED => 'primary',
                        RequestStatus::IN_PROGRESS => 'warning',
                        RequestStatus::RESOLVED => 'success',
                        RequestStatus::CLOSED => 'gray',
                        RequestStatus::REDIRECTED => 'danger',
                    }),
                TextEntry::make('currentDepartment.name')->label('Current Department'),
                TextEntry::make('created_at')->dateTime(),
            ]);
    }
}