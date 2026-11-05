<?php

namespace App\Filament\Admin\Resources\Departments\Pages;

use App\Filament\Admin\Resources\Departments\DepartmentResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/editing-records.md
class EditDepartment extends EditRecord
{
    protected static string $resource = DepartmentResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['description']);
    }
}
