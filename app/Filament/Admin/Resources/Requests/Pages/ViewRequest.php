<?php

namespace App\Filament\Admin\Resources\Requests\Pages;

use App\Filament\Admin\Resources\Requests\RequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRequest extends ViewRecord
{
    protected static string $resource = RequestResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
