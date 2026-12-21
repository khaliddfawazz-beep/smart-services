<?php

namespace App\Services;

use App\Models\Department;
use App\Models\KnowledgeArticle;

/**
 * @see https://laravel.com/docs/12.x/eloquent#retrieving-models
 */
class KnowledgeArticleDocumentBuilder
{
    public function __construct(
        private readonly KnowledgeArticleBlockFormatter $formatter,
        private readonly KnowledgeArticleLengthGuard $lengthGuard,
    ) {}

    public function build(Department $department): KnowledgeArticleDocument
    {
        $articles = KnowledgeArticle::query()
            ->where('department_id', $department->getKey())
            ->where('is_published', true)
            ->orderBy('id')
            ->with('category:id,name_ar')
            ->get(['id', 'title', 'content', 'category_id']);

        $blocks = [];
        $articleIds = [];

        foreach ($articles as $article) {
            $categoryName = $article->category?->name_ar;

            $this->lengthGuard->validate(
                $article->getKey(),
                (string) $article->title,
                (string) $article->content,
                $categoryName,
            );

            $blocks[] = $this->formatter->format(
                $article->getKey(),
                (string) $article->title,
                (string) $article->content,
                $categoryName,
            );
            $articleIds[] = (int) $article->getKey();
        }

        $delimiter = (string) config('knowledge.delimiter', '=====');
        $text = implode("\n\n{$delimiter}\n\n", $blocks);

        return new KnowledgeArticleDocument(
            text: $text,
            articleIds: $articleIds,
            hash: hash('sha256', $text),
        );
    }
}
