<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Schemas;

use App\Models\Category;
use App\Models\KnowledgeArticle;
use App\Services\KnowledgeArticleBlockFormatter;
use App\Services\KnowledgeArticleLengthGuard;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

// Filament v4 docs: https://filamentphp.com/docs/4.x/forms/validation
// Filament v4 docs: https://filamentphp.com/docs/4.x/forms/textarea
class KnowledgeArticleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->label(__('knowledge_articles.fields.title'))
                    ->required()
                    ->maxLength(fn (): int => (int) config('knowledge.max_title_chars', 150))
                    ->validationMessages([
                        'max' => __('knowledge_articles.validation.title_too_long', [
                            'max' => (int) config('knowledge.max_title_chars', 150),
                        ]),
                    ]),
                Select::make('category_id')
                    ->label(__('knowledge_articles.fields.category'))
                    ->options(fn (): array => Category::query()
                        ->active()
                        ->where('department_id', Auth::user()?->department_id)
                        ->orderBy('sort_order')
                        ->get()
                        ->mapWithKeys(fn (Category $category): array => [
                            $category->getKey() => $category->localized_name,
                        ])
                        ->all())
                    ->searchable()
                    ->preload(),
                Textarea::make('content')
                    ->label(__('knowledge_articles.fields.content'))
                    ->required()
                    ->rules([
                        fn (Get $get, ?KnowledgeArticle $record): Closure => function (
                            string $attribute,
                            mixed $value,
                            Closure $fail,
                        ) use ($get, $record): void {
                            $errors = app(KnowledgeArticleLengthGuard::class)->errors(
                                $record?->getKey() ?? PHP_INT_MAX,
                                (string) $get('title'),
                                (string) $value,
                            );

                            if (isset($errors['content'])) {
                                $fail($errors['content'][0]);
                            }
                        },
                    ])
                    ->live(debounce: 500)
                    ->hint(fn (Get $get, ?KnowledgeArticle $record): string => __(
                        'knowledge_articles.fields.content_counter',
                        [
                            'count' => app(KnowledgeArticleBlockFormatter::class)->characterCount(
                                $record?->getKey() ?? PHP_INT_MAX,
                                (string) $get('title'),
                                (string) $get('content'),
                            ),
                            'max' => (int) config('knowledge.max_article_chars', 2500),
                        ],
                    ))
                    ->columnSpanFull(),
                Textarea::make('source_note')
                    ->label(__('knowledge_articles.fields.source_note'))
                    ->nullable()
                    ->columnSpanFull(),
                Toggle::make('is_published')
                    ->label(__('knowledge_articles.fields.is_published'))
                    ->default(true),
                Section::make(__('knowledge_articles.fields.ai_sync_status'))
                    ->schema([
                        TextInput::make('sync_status')
                            ->label(__('knowledge_articles.fields.sync_status'))
                            ->default('not_synced')
                            ->readOnly()
                            ->saved(false)
                            ->hint(__('knowledge_articles.fields.ai_sync_status')),
                        TextInput::make('store_name')
                            ->label(__('knowledge_articles.fields.store_name'))
                            ->readOnly()
                            ->saved(false),
                        TextInput::make('last_synced_at')
                            ->label(__('knowledge_articles.fields.last_synced_at'))
                            ->readOnly()
                            ->saved(false),
                    ])
                    ->columns(3),
            ]);
    }
}
