<?php

namespace App\Jobs;

use App\Models\Department;
use App\Services\SyncDepartmentKnowledge;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * @see https://laravel.com/docs/12.x/queues#unique-jobs
 */
class SyncDepartmentKnowledgeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $departmentId)
    {
        $this->connection = 'database';
        $this->afterCommit = true;
    }

    public function uniqueId(): string
    {
        return (string) $this->departmentId;
    }

    public function handle(SyncDepartmentKnowledge $syncDepartmentKnowledge): void
    {
        $department = Department::query()->find($this->departmentId);

        if ($department !== null) {
            $syncDepartmentKnowledge->sync($department);
        }
    }
}
