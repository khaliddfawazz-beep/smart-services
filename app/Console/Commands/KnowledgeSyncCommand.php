<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Services\SyncDepartmentKnowledge;
use Illuminate\Console\Command;

/**
 * @see https://laravel.com/docs/12.x/artisan#writing-commands
 */
class KnowledgeSyncCommand extends Command
{
    protected $signature = 'knowledge:sync {department?} {--check}';

    protected $description = 'Synchronize department knowledge documents with Dify.';

    public function handle(SyncDepartmentKnowledge $syncDepartmentKnowledge): int
    {
        $departmentSlug = $this->argument('department');
        $departments = Department::query()
            ->when(
                is_string($departmentSlug) && trim($departmentSlug) !== '',
                fn ($query) => $query->where('slug', strtolower(trim($departmentSlug))),
            )
            ->orderBy('id')
            ->get();

        if ($departments->isEmpty()) {
            $this->error('No matching department was found.');

            return self::FAILURE;
        }

        $states = [];

        if ($this->option('check')) {
            foreach ($departments as $department) {
                array_push(
                    $states,
                    ...$syncDepartmentKnowledge->checkIndexingStatus($department),
                );
            }
        } else {
            foreach ($departments as $department) {
                $states[] = $syncDepartmentKnowledge->sync($department);
            }
        }

        $this->table(
            ['Department', 'Status', 'Dify document', 'Batch'],
            array_map(
                static fn ($state): array => [
                    $state->department->slug ?? $departments->firstWhere('id', $state->department_id)?->slug,
                    $state->status,
                    $state->dify_document_id,
                    $state->last_batch_id,
                ],
                $states,
            ),
        );

        return collect($states)->contains(fn ($state): bool => $state->status === 'failed')
            ? self::FAILURE
            : self::SUCCESS;
    }
}
