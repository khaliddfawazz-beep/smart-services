<?php

namespace App\Services;

/**
 * @see https://www.php.net/manual/en/language.oop5.properties.php#language.oop5.properties.readonly-properties
 */
final readonly class KnowledgeArticleDocument
{
    /**
     * @param  list<int>  $articleIds
     */
    public function __construct(
        public string $text,
        public array $articleIds,
        public string $hash,
    ) {}
}
