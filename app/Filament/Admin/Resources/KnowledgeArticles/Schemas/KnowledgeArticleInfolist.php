<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Schemas;

use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/overview.md
class KnowledgeArticleInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('title')->label(__('knowledge_articles.fields.title')),
                TextEntry::make('category.name')
                    ->label(__('knowledge_articles.fields.category'))
                    ->placeholder('-'),
                TextEntry::make('content')
                    ->label(__('knowledge_articles.fields.content'))
                    ->columnSpanFull(),
                IconEntry::make('is_published')
                    ->label(__('knowledge_articles.fields.is_published'))
                    ->boolean(),
                TextEntry::make('sync_status')
                    ->label(__('knowledge_articles.fields.sync_status')),
                TextEntry::make('store_name')
                    ->label(__('knowledge_articles.fields.store_name'))
                    ->placeholder('-'),
                TextEntry::make('last_synced_at')
                    ->label(__('knowledge_articles.fields.last_synced_at'))
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }
}
