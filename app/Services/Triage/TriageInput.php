<?php

namespace App\Services\Triage;

use InvalidArgumentException;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class TriageInput
{
    public function __construct(
        public string $title,
        public string $description,
        public ?string $location = null,
    ) {
        if ($this->clean($title) === '' && $this->clean($description) === '') {
            throw new InvalidArgumentException('A title or description is required for triage.');
        }
    }

    public function studentText(): string
    {
        $lines = [
            'Title: '.$this->clean($this->title),
            'Description: '.$this->clean($this->description),
        ];
        $location = $this->location === null ? '' : $this->clean($this->location);

        if ($location !== '') {
            $lines[] = 'Location: '.$location;
        }

        $text = implode("\n", $lines);
        $maxChars = max(0, (int) config('ai.max_input_chars', 1500));

        return mb_substr($text, 0, $maxChars, 'UTF-8');
    }

    private function clean(string $value): string
    {
        $value = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim($value);
    }
}
