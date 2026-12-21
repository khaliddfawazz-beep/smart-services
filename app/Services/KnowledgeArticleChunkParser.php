<?php

namespace App\Services;

/**
 * @see https://www.php.net/manual/en/function.preg-match.php
 */
class KnowledgeArticleChunkParser
{
    public function parse(string $chunk): ?KnowledgeArticleChunk
    {
        $chunk = str_replace(["\r\n", "\r"], "\n", $chunk);
        $lines = explode("\n", $chunk);
        $markerLineIndex = null;
        $markerLine = null;

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            $markerLineIndex = $index;
            $markerLine = trim($line);
            break;
        }

        if ($markerLineIndex === null || $markerLine === null) {
            return null;
        }

        $prefix = preg_quote((string) config('knowledge.marker_prefix', '[[A:'), '/');

        if (! preg_match('/^'.$prefix.'([0-9]+)\]\](?:[ \t]+(.*))?$/D', $markerLine, $matches)) {
            return null;
        }

        $normalizedId = ltrim($matches[1], '0');
        $normalizedId = $normalizedId === '' ? '0' : $normalizedId;
        $maximumId = (string) PHP_INT_MAX;

        if (
            strlen($normalizedId) > strlen($maximumId)
            || (
                strlen($normalizedId) === strlen($maximumId)
                && strcmp($normalizedId, $maximumId) > 0
            )
        ) {
            return null;
        }

        return new KnowledgeArticleChunk(
            articleId: (int) $normalizedId,
            title: $matches[2] ?? '',
            body: trim(implode("\n", array_slice($lines, $markerLineIndex + 1))),
        );
    }
}
