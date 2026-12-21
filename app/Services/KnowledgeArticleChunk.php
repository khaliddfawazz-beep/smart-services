<?php

namespace App\Services;

/**
 * @see https://www.php.net/manual/en/language.oop5.properties.php#language.oop5.properties.readonly-properties
 */
final readonly class KnowledgeArticleChunk
{
    public function __construct(
        public int $articleId,
        public string $title,
        public string $body,
    ) {}
}
