<?php

namespace App\Services\Triage;

use App\Models\Department;
use Illuminate\Database\Eloquent\Relations\HasMany;
use JsonException;

/**
 * @see https://laravel.com/docs/12.x/eloquent#retrieving-models
 */
class TriageCatalogBuilder
{
    /**
     * @return list<array{slug: string, description?: string, categories: list<string>}>
     */
    public function build(): array
    {
        $maxDescriptionChars = max(0, (int) config('ai.catalog_description_max_chars', 400));

        return Department::query()
            ->with([
                'categories' => static fn (HasMany $query): HasMany => $query
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id'),
            ])
            ->orderBy('id')
            ->get()
            ->map(function (Department $department) use ($maxDescriptionChars): array {
                $entry = [
                    'slug' => $department->slug,
                ];
                $description = (string) ($department->description ?? '');
                $description = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $description) ?? '';
                $description = trim($description);

                $description = mb_substr($description, 0, $maxDescriptionChars, 'UTF-8');

                if ($description !== '') {
                    $entry['description'] = $description;
                }

                $entry['categories'] = $department->categories
                    ->pluck('key')
                    ->map(static fn (string $key): string => $key)
                    ->values()
                    ->all();

                return $entry;
            })
            ->values()
            ->all();
    }

    /**
     * @throws JsonException
     */
    public function toJson(): string
    {
        return json_encode($this->build(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
