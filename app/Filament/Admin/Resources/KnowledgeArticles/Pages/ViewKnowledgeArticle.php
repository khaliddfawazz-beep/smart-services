<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Pages;

use App\Filament\Admin\Resources\KnowledgeArticles\KnowledgeArticleResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/viewing-records.md
class ViewKnowledgeArticle extends ViewRecord
{
    protected static string $resource = KnowledgeArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
