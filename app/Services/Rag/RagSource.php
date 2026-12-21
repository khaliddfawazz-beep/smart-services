<?php

namespace App\Services\Rag;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class RagSource
{
    public function __construct(
        public int $articleId,
        public string $title,
        public float $score,
    ) {}
}
