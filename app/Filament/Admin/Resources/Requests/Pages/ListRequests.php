<?php

namespace App\Filament\Admin\Resources\Requests\Pages;

use App\Filament\Admin\Resources\Requests\RequestResource;
use Filament\Resources\Pages\ListRecords;

class ListRequests extends ListRecords
{
    protected static string $resource = RequestResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
