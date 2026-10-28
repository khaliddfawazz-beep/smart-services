<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Pages;

use App\Filament\Admin\Resources\KnowledgeArticles\KnowledgeArticleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/listing-records.md
class ListKnowledgeArticles extends ListRecords
{
    protected static string $resource = KnowledgeArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
