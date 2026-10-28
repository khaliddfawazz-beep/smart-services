<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/overview.md
class KnowledgeArticlesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(__('knowledge_articles.fields.title'))
                    ->searchable(),
                TextColumn::make('category.name')
                    ->label(__('knowledge_articles.fields.category'))
                    ->placeholder('-'),
                IconColumn::make('is_published')
                    ->label(__('knowledge_articles.fields.is_published'))
                    ->boolean(),
                TextColumn::make('sync_status')
                    ->label(__('knowledge_articles.fields.sync_status'))
                    ->badge(),
                TextColumn::make('updated_at')
                    ->label(__('knowledge_articles.fields.updated_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('category_id')
                    ->label(__('knowledge_articles.fields.category'))
                    ->relationship(
                        'category',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->where('department_id', Auth::user()?->department_id),
                    ),
                SelectFilter::make('is_published')
                    ->label(__('knowledge_articles.fields.is_published'))
                    ->options([
                        1 => __('knowledge_articles.published'),
                        0 => __('knowledge_articles.unpublished'),
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
