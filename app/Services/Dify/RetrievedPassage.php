<?php

namespace App\Services\Dify;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class RetrievedPassage
{
    /**
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        public float $score,
        public string $content,
        public ?string $documentId,
        public ?string $documentName,
        public array $metadata,
    ) {}
}
