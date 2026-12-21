<?php

namespace App\Services\Triage;

/**
 * @see https://www.php.net/manual/en/function.preg-match.php
 */
class SafetyKeywordDetector
{
    /**
     * @return list<string>
     */
    public function detect(string $text): array
    {
        $normalizedText = $this->normalize($text);
        $matches = [];

        foreach (config('ai.safety.terms', []) as $term) {
            if (! is_string($term) || trim($term) === '') {
                continue;
            }

            $normalizedTerm = $this->normalize($term);

            if ($normalizedTerm === '') {
                continue;
            }

            $termPattern = $normalizedTerm === 'smell of gas'
                ? 'smell(?:\s+of)?\s+gas'
                : preg_quote($normalizedTerm, '~');
            $pattern = '~(*UCP)(?<![\p{L}\p{N}_])'.$termPattern.'(?![\p{L}\p{N}_])~u';

            if (preg_match($pattern, $normalizedText) === 1) {
                $matches[] = $term;
            }
        }

        return array_values(array_unique($matches));
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace(['أ', 'إ', 'آ', 'ى', 'ـ'], ['ا', 'ا', 'ا', 'ي', ''], $text);
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return trim($text);
    }
}
