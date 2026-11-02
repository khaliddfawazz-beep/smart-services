<?php

use App\Enums\UserRole;
use App\Models\AiResult;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

test('development seeder creates the deterministic demo dataset idempotently', function () {
    $previousEnvironment = $_ENV['STUDENT_PASSWORD'] ?? null;
    $previousServer = $_SERVER['STUDENT_PASSWORD'] ?? null;
    $previousProcess = getenv('STUDENT_PASSWORD');

    $_ENV['STUDENT_PASSWORD'] = 'TestStudentPassword2026!';
    $_SERVER['STUDENT_PASSWORD'] = 'TestStudentPassword2026!';
    putenv('STUDENT_PASSWORD=TestStudentPassword2026!');

    try {
        $this->seed(DatabaseSeeder::class);

        expect(User::query()->where('role', UserRole::STUDENT->value)->count())->toBe(5)
            ->and(ServiceRequest::query()->count())->toBe(20)
            ->and(RequestEvent::query()->where('event_type', 'created')->count())->toBe(20)
            ->and(AiResult::query()->count())->toBe(5)
            ->and(KnowledgeArticle::query()->count())->toBe(8);

        $linkedRequests = ServiceRequest::query()->whereNotNull('ai_result_id')->get();
        $standaloneAnalyses = AiResult::query()->where('outcome', 'solved')->get();

        expect($linkedRequests)->toHaveCount(3)
            ->and($linkedRequests->every(fn (ServiceRequest $request): bool => $request->aiResult !== null))->toBeTrue()
            ->and($standaloneAnalyses)->toHaveCount(2)
            ->and($standaloneAnalyses->every(fn (AiResult $analysis): bool => $analysis->ticket === null))->toBeTrue();

        $students = User::query()->where('role', UserRole::STUDENT->value)->get();
        $studentIds = $students->pluck('student_id');

        expect($studentIds->filter()->unique()->count())->toBe(5)
            ->and($students->every(fn (User $student): bool => is_string($student->student_id)
                && strlen($student->student_id) <= 20))->toBeTrue()
            ->and($students->every(fn (User $student): bool => str_ends_with(
                $student->email,
                '@'.strtolower((string) config('auth.student_email_domain')),
            )))->toBeTrue();

        $articleCountsByDepartment = KnowledgeArticle::query()
            ->selectRaw('department_id, COUNT(*) as article_count')
            ->groupBy('department_id')
            ->pluck('article_count', 'department_id');
        $departmentIds = Department::query()->pluck('id', 'name');

        expect($articleCountsByDepartment[$departmentIds['IT Support']])->toBe(5)
            ->and($articleCountsByDepartment[$departmentIds['Maintenance & Facilities']])->toBe(3)
            ->and($articleCountsByDepartment->get($departmentIds['Student Affairs'], 0))->toBe(0);

        $this->seed(DatabaseSeeder::class);

        expect(User::query()->where('role', UserRole::STUDENT->value)->count())->toBe(5)
            ->and(ServiceRequest::query()->count())->toBe(20)
            ->and(RequestEvent::query()->where('event_type', 'created')->count())->toBe(20)
            ->and(AiResult::query()->count())->toBe(5)
            ->and(KnowledgeArticle::query()->count())->toBe(8);
    } finally {
        if ($previousEnvironment === null) {
            unset($_ENV['STUDENT_PASSWORD']);
        } else {
            $_ENV['STUDENT_PASSWORD'] = $previousEnvironment;
        }

        if ($previousServer === null) {
            unset($_SERVER['STUDENT_PASSWORD']);
        } else {
            $_SERVER['STUDENT_PASSWORD'] = $previousServer;
        }

        putenv($previousProcess === false ? 'STUDENT_PASSWORD' : "STUDENT_PASSWORD={$previousProcess}");
    }
});
