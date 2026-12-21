<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * @see https://laravel.com/docs/12.x/eloquent#inserting-and-updating-models
 * @see https://www.php.net/manual/en/class.ziparchive.php
 * @see https://www.php.net/manual/en/class.domdocument.php
 */
class KnowledgeArticleDocxImporter
{
    private const WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function __construct(
        private readonly KnowledgeArticleLengthGuard $lengthGuard,
    ) {}

    /**
     * @return array{
     *     rows: list<array{number: int, title: string, action: string, notes: string}>,
     *     totals: array{create: int, update: int, skip: int, error: int},
     *     hasErrors: bool
     * }
     */
    public function import(Department $department, string $path, bool $dryRun, bool $update): array
    {
        $tables = $this->parseDocument($path);
        $categories = Category::query()
            ->where('department_id', $department->getKey())
            ->orderBy('id')
            ->get(['id', 'name_ar']);
        $availableCategoryNames = $categories->pluck('name_ar')->implode(', ');
        $articles = KnowledgeArticle::query()
            ->where('department_id', $department->getKey())
            ->orderBy('id')
            ->get();
        $articlesByTitle = [];

        foreach ($articles as $article) {
            $key = $this->normalizeTitle((string) $article->title);
            $articlesByTitle[$key] ??= $article;
        }

        $plannedTitles = [];
        $rows = [];
        $totals = ['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];

        foreach ($tables as $table) {
            if (isset($table['error'])) {
                $rows[] = [
                    'number' => $table['number'],
                    'title' => '',
                    'action' => 'error',
                    'notes' => $table['error'],
                ];
                $totals['error']++;

                continue;
            }

            $fields = $table['fields'];
            $title = $fields['title'];
            $content = $fields['content'];
            $titleKey = $this->normalizeTitle($title);
            $existing = $articlesByTitle[$titleKey] ?? null;
            $notes = [];
            $isPublished = null;

            if (array_key_exists('published', $fields)) {
                $published = $this->parsePublished($fields['published']);

                if ($published === null) {
                    $isPublished = false;
                    $notes[] = "Warning: unknown published value [{$fields['published']}]; using false.";
                } else {
                    $isPublished = $published;
                }
            }

            $category = null;

            if (array_key_exists('category', $fields)) {
                [$category, $categoryWarning] = $this->matchCategory($fields['category'], $categories);

                if ($categoryWarning !== null) {
                    $notes[] = "Warning: {$categoryWarning}. Available categories: {$availableCategoryNames}.";
                }
            }

            $articleIdForValidation = $existing?->getKey() ?? PHP_INT_MAX;
            $validationErrors = $this->lengthGuard->errors($articleIdForValidation, $title, $content);

            if ($validationErrors !== []) {
                $rows[] = [
                    'number' => $table['number'],
                    'title' => $title,
                    'action' => 'error',
                    'notes' => implode(' ', [...$notes, ...array_merge(...array_values($validationErrors))]),
                ];
                $totals['error']++;

                continue;
            }

            if ($existing === null && isset($plannedTitles[$titleKey])) {
                $rows[] = [
                    'number' => $table['number'],
                    'title' => $title,
                    'action' => 'skip',
                    'notes' => implode(' ', [...$notes, 'Duplicate normalized title earlier in this file.']),
                ];
                $totals['skip']++;

                continue;
            }

            if ($existing !== null && ! $update) {
                $rows[] = [
                    'number' => $table['number'],
                    'title' => $title,
                    'action' => 'skip',
                    'notes' => implode(' ', [...$notes, 'An article with this normalized title already exists.']),
                ];
                $totals['skip']++;

                continue;
            }

            $changedFields = $this->changedFields($existing, $fields, $content, $category, $isPublished ?? null);

            if ($existing !== null && $changedFields === []) {
                $rows[] = [
                    'number' => $table['number'],
                    'title' => $title,
                    'action' => 'skip',
                    'notes' => implode(' ', [...$notes, 'No changes.']),
                ];
                $totals['skip']++;

                continue;
            }

            $action = $existing === null ? 'create' : 'update';

            if ($dryRun) {
                if ($existing === null) {
                    $plannedTitles[$titleKey] = true;
                }

                $rows[] = [
                    'number' => $table['number'],
                    'title' => $title,
                    'action' => $action,
                    'notes' => implode(' ', [...$notes, 'Dry run; no database changes made.']),
                ];
                $totals[$action]++;

                continue;
            }

            $article = $existing ?? new KnowledgeArticle;

            if ($existing === null) {
                $article->forceFill([
                    'department_id' => $department->getKey(),
                    'title' => $title,
                    'content' => $content,
                ]);

                if (array_key_exists('category', $fields)) {
                    $article->category_id = $category?->getKey();
                }

                if (array_key_exists('source_note', $fields)) {
                    $article->source_note = $this->nullableText($fields['source_note']);
                }

                if (array_key_exists('published', $fields)) {
                    $article->is_published = $isPublished;
                }
            } else {
                $article->content = $content;

                if (array_key_exists('category', $fields)) {
                    $article->category_id = $category?->getKey();
                }

                if (array_key_exists('source_note', $fields)) {
                    $article->source_note = $this->nullableText($fields['source_note']);
                }

                if (array_key_exists('published', $fields)) {
                    $article->is_published = $isPublished;
                }
            }

            if (! $article->save()) {
                $rows[] = [
                    'number' => $table['number'],
                    'title' => $title,
                    'action' => 'error',
                    'notes' => implode(' ', [...$notes, 'The article could not be saved.']),
                ];
                $totals['error']++;

                continue;
            }

            $articlesByTitle[$titleKey] = $article;
            $rows[] = [
                'number' => $table['number'],
                'title' => $title,
                'action' => $action,
                'notes' => implode(' ', $notes),
            ];
            $totals[$action]++;
        }

        return [
            'rows' => $rows,
            'totals' => $totals,
            'hasErrors' => $totals['error'] > 0,
        ];
    }

    /**
     * @return list<array{number: int, fields?: array<string, string>, error?: string}>
     */
    private function parseDocument(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("The DOCX file [{$path}] does not exist or is not readable.");
        }

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'docx') {
            throw new RuntimeException("The input file [{$path}] must have a .docx extension.");
        }

        if (! class_exists(ZipArchive::class) || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('Import requires the PHP zip and dom extensions.');
        }

        $archive = new ZipArchive;

        if ($archive->open($path) !== true) {
            throw new RuntimeException("The DOCX file [{$path}] is not a valid DOCX archive.");
        }

        try {
            $contentTypes = $archive->getFromName('[Content_Types].xml');
            $relationships = $archive->getFromName('_rels/.rels');
            $xml = $archive->getFromName('word/document.xml');
        } finally {
            $archive->close();
        }

        if (! is_string($contentTypes) || ! is_string($relationships) || ! is_string($xml)) {
            throw new RuntimeException("The DOCX file [{$path}] is missing required package files.");
        }

        $contentTypesDocument = $this->loadXml($contentTypes, '[Content_Types].xml');
        $contentTypesRoot = $contentTypesDocument->documentElement;

        if (
            $contentTypesRoot?->localName !== 'Types'
            || $contentTypesRoot->namespaceURI !== 'http://schemas.openxmlformats.org/package/2006/content-types'
        ) {
            throw new RuntimeException("The DOCX file [{$path}] has invalid content type metadata.");
        }

        $relationshipsDocument = $this->loadXml($relationships, '_rels/.rels');
        $relationshipsRoot = $relationshipsDocument->documentElement;

        if (
            $relationshipsRoot?->localName !== 'Relationships'
            || $relationshipsRoot->namespaceURI !== 'http://schemas.openxmlformats.org/package/2006/relationships'
        ) {
            throw new RuntimeException("The DOCX file [{$path}] has invalid package relationships.");
        }

        $hasMainDocument = false;

        foreach ($relationshipsRoot->getElementsByTagNameNS(
            'http://schemas.openxmlformats.org/package/2006/relationships',
            'Relationship',
        ) as $relationship) {
            if (
                $relationship instanceof DOMElement
                && $relationship->getAttribute('Type') === 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument'
                && ltrim($relationship->getAttribute('Target'), '/') === 'word/document.xml'
            ) {
                $hasMainDocument = true;

                break;
            }
        }

        if (! $hasMainDocument) {
            throw new RuntimeException("The DOCX file [{$path}] has no relationship to its main document.");
        }

        $document = $this->loadXml($xml, 'word/document.xml');
        $documentRoot = $document->documentElement;

        if (
            $documentRoot?->localName !== 'document'
            || $documentRoot->namespaceURI !== self::WORD_NAMESPACE
        ) {
            throw new RuntimeException("The DOCX file [{$path}] has invalid Word document XML.");
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NAMESPACE);
        $wordTables = $xpath->query('//w:tbl');

        if ($wordTables === false) {
            throw new RuntimeException("The DOCX file [{$path}] could not be parsed.");
        }

        $tables = [];

        foreach ($wordTables as $tableIndex => $wordTable) {
            if (! $wordTable instanceof DOMElement) {
                continue;
            }

            $position = $tableIndex + 1;
            $rows = $xpath->query('./w:tr', $wordTable);

            if ($rows === false) {
                throw new RuntimeException("The DOCX table at position {$position} could not be read.");
            }

            $fields = [];
            $unknownLabels = [];
            $duplicateLabels = [];

            foreach ($rows as $row) {
                $cells = $xpath->query('./w:tc', $row);

                if ($cells === false || $cells->length < 2) {
                    $unknownLabels[] = '(row with fewer than two cells)';

                    continue;
                }

                $label = $this->normalizeLabel($this->cellText($cells->item(0), $xpath));
                $value = $this->cellText($cells->item(1), $xpath);

                if ($label === '' && $value === '') {
                    continue;
                }

                $field = $this->knownField($label);

                if ($field === null) {
                    $unknownLabels[] = $label === '' ? '(empty label)' : $label;

                    continue;
                }

                if (array_key_exists($field, $fields)) {
                    $duplicateLabels[] = $label;

                    continue;
                }

                $fields[$field] = $value;
            }

            if ($unknownLabels !== [] || $duplicateLabels !== []) {
                $labels = array_values(array_unique([...$unknownLabels, ...$duplicateLabels]));
                $tables[] = [
                    'number' => $position,
                    'error' => "Table {$position} contains unrecognized or duplicate labels: ".implode(', ', $labels).'.',
                ];

                continue;
            }

            $missingFields = array_values(array_filter(
                ['title', 'content'],
                fn (string $field): bool => ! isset($fields[$field]) || trim($fields[$field]) === '',
            ));

            if ($missingFields !== []) {
                $tables[] = [
                    'number' => $position,
                    'error' => "Table {$position} is missing required fields: ".implode(', ', $missingFields).'.',
                ];

                continue;
            }

            $tables[] = [
                'number' => $position,
                'fields' => $fields,
            ];
        }

        return $tables;
    }

    private function loadXml(string $xml, string $part): DOMDocument
    {
        $document = new DOMDocument;
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $previousErrorMode = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }

        if (! $loaded) {
            throw new RuntimeException("The DOCX package part [{$part}] contains invalid XML.");
        }

        return $document;
    }

    private function cellText(DOMNode $cell, DOMXPath $xpath): string
    {
        $paragraphs = $xpath->query('.//w:p', $cell);

        if ($paragraphs === false) {
            return '';
        }

        $text = [];

        foreach ($paragraphs as $paragraph) {
            $text[] = $this->wordNodeText($paragraph);
        }

        $value = implode("\n", $text);
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/\n{3,}/u', "\n\n", $value) ?? $value;

        return trim($value);
    }

    private function wordNodeText(DOMNode $node): string
    {
        if (
            $node instanceof DOMElement
            && $node->namespaceURI === self::WORD_NAMESPACE
        ) {
            if ($node->localName === 't') {
                return $node->textContent;
            }

            if ($node->localName === 'tab') {
                return ' ';
            }

            if (in_array($node->localName, ['br', 'cr'], true)) {
                return "\n";
            }
        }

        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= $this->wordNodeText($child);
        }

        return $text;
    }

    private function normalizeLabel(string $label): string
    {
        $label = str_replace(["\u{0640}", '*'], '', $label);
        $label = preg_replace('/\s+/u', ' ', $label) ?? $label;

        return trim($label);
    }

    private function knownField(string $label): ?string
    {
        return match ($this->normalizeLabel($label)) {
            'العنوان' => 'title',
            'التصنيف' => 'category',
            'المحتوى' => 'content',
            'منشور' => 'published',
            'المصدر (للتوثيق فقط)' => 'source_note',
            default => null,
        };
    }

    private function parsePublished(string $value): ?bool
    {
        $value = trim($value);

        if (str_starts_with($value, 'نعم')) {
            return true;
        }

        if (str_starts_with($value, 'لا')) {
            return false;
        }

        return match (mb_strtolower($value, 'UTF-8')) {
            'yes', 'true', '1' => true,
            'no', 'false', '0' => false,
            default => null,
        };
    }

    /**
     * @param  EloquentCollection<int, Category>  $categories
     * @return array{?Category, ?string}
     */
    private function matchCategory(string $label, EloquentCollection $categories): array
    {
        $normalizedLabel = $this->normalizeTitle($label);

        if ($normalizedLabel === '') {
            return [null, 'empty category label did not match'];
        }

        $exact = $categories->filter(
            fn (Category $category): bool => $this->normalizeTitle((string) $category->name_ar) === $normalizedLabel,
        );

        if ($exact->count() === 1) {
            return [$exact->first(), null];
        }

        if ($exact->count() > 1) {
            return [null, "category label [{$label}] matched multiple exact category names"];
        }

        $contains = $categories->filter(function (Category $category) use ($normalizedLabel): bool {
            $name = $this->normalizeTitle((string) $category->name_ar);

            return $name !== ''
                && (str_contains($normalizedLabel, $name) || str_contains($name, $normalizedLabel));
        });

        if ($contains->count() === 1) {
            return [$contains->first(), null];
        }

        if ($contains->count() > 1) {
            return [null, "category label [{$label}] matched multiple category names"];
        }

        return [null, "category label [{$label}] did not match"];
    }

    private function normalizeTitle(string $title): string
    {
        $title = str_replace("\u{0640}", '', $title);
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;

        return mb_strtolower(trim($title), 'UTF-8');
    }

    private function nullableText(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, string>  $fields
     * @return list<string>
     */
    private function changedFields(
        ?KnowledgeArticle $existing,
        array $fields,
        string $content,
        ?Category $category,
        ?bool $isPublished,
    ): array {
        if ($existing === null) {
            return ['title', 'content'];
        }

        $changed = [];

        if ((string) $existing->content !== $content) {
            $changed[] = 'content';
        }

        if (
            array_key_exists('category', $fields)
            && (int) $existing->category_id !== (int) ($category?->getKey() ?? 0)
        ) {
            $changed[] = 'category_id';
        }

        if (
            array_key_exists('published', $fields)
            && (bool) $existing->is_published !== (bool) $isPublished
        ) {
            $changed[] = 'is_published';
        }

        if (
            array_key_exists('source_note', $fields)
            && $existing->source_note !== $this->nullableText($fields['source_note'])
        ) {
            $changed[] = 'source_note';
        }

        return $changed;
    }
}
