<?php

namespace App\Services\Dify;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class RetrievalResult
{
    /**
     * @param  list<RetrievedPassage>  $passages
     */
    public function __construct(
        public array $passages,
        public int $latencyMs,
    ) {}
}
