<?php

namespace App\Services\Rag;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class RagInput
{
    public string $locale;

    public function __construct(
        public string $question,
        public string $departmentSlug,
        string $locale,
        public bool $safetyRisk,
        public int $studentId,
    ) {
        $this->locale = in_array($locale, ['ar', 'en'], true) ? $locale : 'ar';
    }
}
