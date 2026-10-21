<?php

namespace App\Filament\Admin\Resources\Requests\Pages;

use App\Filament\Admin\Resources\Requests\RequestResource;
use Filament\Resources\Pages\CreateRecord;

class CreateRequest extends CreateRecord
{
    protected static string $resource = RequestResource::class;
}
