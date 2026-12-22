<?php

namespace App\Services;

/**
 * @see https://laravel.com/docs/12.x/validation#rule-max
 */
class KnowledgeArticleBlockFormatter
{
    public function format(int|string $articleId, string $title, string $content, ?string $categoryName = null): string
    {
        $marker = (string) config('knowledge.marker_prefix', '[[A:').$articleId.']] ';
        $title = str_replace("\n", ' ', $this->sanitize($title));
        $content = $this->sanitize($content);
        $lines = [$marker.$title];

        if ($categoryName !== null && trim($categoryName) !== '') {
            $categoryName = str_replace("\n", ' ', $this->sanitize($categoryName));
            $lines[] = 'التصنيف: '.$categoryName;
        }

        $lines[] = $content;

        return trim(implode("\n", $lines));
    }

    public function characterCount(int|string $articleId, string $title, string $content, ?string $categoryName = null): int
    {
        return mb_strlen($this->format($articleId, $title, $content, $categoryName), 'UTF-8');
    }

    private function sanitize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $markerPrefixes = array_unique([
            '[[A:',
            (string) config('knowledge.marker_prefix', '[[A:'),
        ]);

        foreach ($markerPrefixes as $prefix) {
            if (str_starts_with($prefix, '[[')) {
                $text = str_replace($prefix, '['.substr($prefix, 2), $text);
            }
        }

        $text = preg_replace('/^={3,}$/m', '---', $text) ?? $text;

        $delimiter = (string) config('knowledge.delimiter', '=====');

        if ($delimiter !== '' && ! preg_match('/^={3,}$/D', $delimiter) && ! str_contains($delimiter, "\n")) {
            $text = preg_replace('/^'.preg_quote($delimiter, '/').'$/m', '[delimiter removed]', $text) ?? $text;
        }

        $text = preg_replace('/\n(?:[ \t]*\n){2,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
