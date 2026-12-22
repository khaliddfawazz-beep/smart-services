<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * @see https://laravel.com/docs/12.x/validation#manually-creating-validators
 */
class KnowledgeArticleLengthGuard
{
    public function __construct(
        private readonly KnowledgeArticleBlockFormatter $formatter,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public function errors(int|string $articleId, string $title, string $content, ?string $categoryName = null): array
    {
        $errors = [];
        $maxTitleChars = (int) config('knowledge.max_title_chars', 150);
        $maxArticleChars = (int) config('knowledge.max_article_chars', 2500);

        if (mb_strlen($title, 'UTF-8') > $maxTitleChars) {
            $errors['title'][] = __('knowledge_articles.validation.title_too_long', [
                'max' => $maxTitleChars,
            ]);
        }

        if ($this->formatter->characterCount($articleId, $title, $content, $categoryName) > $maxArticleChars) {
            $errors['content'][] = __('knowledge_articles.validation.article_too_long', [
                'max' => $maxArticleChars,
            ]);
        }

        return $errors;
    }

    public function validate(int|string $articleId, string $title, string $content, ?string $categoryName = null): void
    {
        $errors = $this->errors($articleId, $title, $content, $categoryName);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
