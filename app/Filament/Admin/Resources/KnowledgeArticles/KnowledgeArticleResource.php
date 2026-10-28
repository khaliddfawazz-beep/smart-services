<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles;

use App\Filament\Admin\Resources\KnowledgeArticles\Pages\CreateKnowledgeArticle;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\EditKnowledgeArticle;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\ListKnowledgeArticles;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\ViewKnowledgeArticle;
use App\Filament\Admin\Resources\KnowledgeArticles\Schemas\KnowledgeArticleForm;
use App\Filament\Admin\Resources\KnowledgeArticles\Schemas\KnowledgeArticleInfolist;
use App\Filament\Admin\Resources\KnowledgeArticles\Tables\KnowledgeArticlesTable;
use App\Models\KnowledgeArticle;
use App\Traits\ScopedToDepartment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/overview.md
class KnowledgeArticleResource extends Resource
{
    use ScopedToDepartment;

    protected static ?string $model = KnowledgeArticle::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getModelLabel(): string
    {
        return __('knowledge_articles.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('knowledge_articles.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('knowledge_articles.navigation');
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return static::scopeForCurrentDepartment(parent::getEloquentQuery(), 'department_id');
    }

    public static function form(Schema $schema): Schema
    {
        return KnowledgeArticleForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return KnowledgeArticleInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return KnowledgeArticlesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKnowledgeArticles::route('/'),
            'create' => CreateKnowledgeArticle::route('/create'),
            'view' => ViewKnowledgeArticle::route('/{record}'),
            'edit' => EditKnowledgeArticle::route('/{record}/edit'),
        ];
    }
}
