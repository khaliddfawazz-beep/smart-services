<?php

namespace App\Filament\Admin\Resources\Departments\Pages;

use App\Filament\Admin\Resources\Departments\DepartmentResource;
use Filament\Resources\Pages\ListRecords;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/listing-records.md
class ListDepartments extends ListRecords
{
    protected static string $resource = DepartmentResource::class;
}
