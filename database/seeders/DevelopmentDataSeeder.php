<?php

namespace Database\Seeders;

use App\Enums\KnowledgeArticleSyncStatus;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\UserRole;
use App\Models\AiResult;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DevelopmentDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $studentPassword = env('STUDENT_PASSWORD');

        if (! is_string($studentPassword) || $studentPassword === '') {
            throw new RuntimeException('Set STUDENT_PASSWORD in the environment before running development seed data.');
        }

        fake()->seed(20261022);

        $departmentNames = [
            'IT Support',
            'Maintenance & Facilities',
            'Student Affairs',
        ];

        $departmentSlugs = [
            'IT Support' => 'it_support',
            'Maintenance & Facilities' => 'maintenance_facilities',
            'Student Affairs' => 'student_affairs',
        ];
        $departments = collect($departmentSlugs)
            ->mapWithKeys(fn (string $slug, string $name): array => [
                $name => Department::firstOrCreate(['slug' => $slug], ['name' => $name]),
            ]);

        $studentEmailDomain = strtolower((string) config('auth.student_email_domain'));
        $students = collect(range(1, 5))->map(function (int $number) use ($studentEmailDomain, $studentPassword): User {
            $email = "student{$number}@{$studentEmailDomain}";
            $legacyEmail = "student{$number}@smart-services.local";
            $student = User::query()
                ->where('role', UserRole::STUDENT)
                ->whereIn('email', [$email, $legacyEmail])
                ->first();

            if (! $student) {
                return User::create([
                    'name' => "Demo Student {$number}",
                    'email' => $email,
                    'student_id' => sprintf('2026%08d', $number),
                    'role' => UserRole::STUDENT,
                    'password' => $studentPassword,
                ]);
            }

            $student->forceFill([
                'email' => $email,
                'student_id' => sprintf('2026%08d', $number),
            ])->save();

            return $student;
        });

        $statuses = RequestStatus::cases();
        $types = RequestType::cases();
        $priorities = RequestPriority::cases();

        foreach (range(1, 20) as $number) {
            $departmentIndex = ($number - 1) % count($departmentNames);
            $departmentName = $departmentNames[$departmentIndex];
            $department = $departments[$departmentName];
            $student = $students[($number - 1) % $students->count()];
            $suggestedDepartment = ($number % 4 === 0)
                ? $departments[$departmentNames[($departmentIndex + 1) % count($departmentNames)]]
                : $department;
            $status = $statuses[($number - 1) % count($statuses)];
            $isRedirected = in_array($number, [5, 11, 17], true);
            $previousDepartment = $isRedirected
                ? $departments[$departmentNames[($departmentIndex + count($departmentNames) - 1) % count($departmentNames)]]
                : null;
            $category = $isRedirected || $number % 3 === 0
                ? null
                : $department->categories()->active()->orderBy('sort_order')->firstOrFail();
            $type = $number % 5 === 0
                ? null
                : $types[($number - 1) % count($types)];

            $serviceRequest = ServiceRequest::query()->firstOrNew([
                'title' => "Development request {$number}",
            ]);
            $createdAt = $serviceRequest->created_at ?? now()->subDays($number);
            $serviceRequest->fill([
                'title' => "Development request {$number}",
                'description' => "Deterministic development request {$number}.",
                'type' => $type,
                'priority' => $priorities[($number - 1) % count($priorities)],
                'category_id' => $category?->id,
            ]);
            $serviceRequest->forceFill([
                'student_id' => $student->id,
                'status' => $status,
                'current_department_id' => $department->id,
                'ai_suggested_department_id' => $suggestedDepartment->id,
                'department_assigned_at' => $isRedirected ? $createdAt->copy()->addHour() : $createdAt,
                'redirect_count' => $isRedirected ? 1 : 0,
                'resolved_at' => $status === RequestStatus::RESOLVED ? now()->subDays($number) : null,
                'closed_at' => $status === RequestStatus::CLOSED ? now()->subDays($number) : null,
            ]);
            $serviceRequest->save();

            RequestEvent::updateOrCreate(
                [
                    'request_id' => $serviceRequest->id,
                    'event_type' => 'created',
                ],
                [
                    'actor_id' => $student->id,
                    'to_value' => $serviceRequest->status->value,
                    'reason' => null,
                    'is_internal' => false,
                ],
            );

            if ($isRedirected) {
                RequestEvent::updateOrCreate(
                    [
                        'request_id' => $serviceRequest->id,
                        'event_type' => 'redirected',
                    ],
                    [
                        'actor_id' => null,
                        'from_value' => (string) $previousDepartment->id,
                        'to_value' => (string) $department->id,
                        'reason' => 'Development seed redirect',
                        'metadata' => ['previous_category_id' => null],
                        'is_internal' => false,
                        'created_at' => $serviceRequest->department_assigned_at,
                    ],
                );
            }

            if ($number <= 3) {
                $analysis = AiResult::firstOrCreate(
                    [
                        'student_id' => $student->id,
                        'input_text' => $serviceRequest->description,
                    ],
                    [
                        'raw_response' => ['seeded' => true],
                        'parsed_data' => [
                            'suggested_department_id' => $suggestedDepartment->id,
                        ],
                        'model' => 'development-seed',
                        'prompt_version' => 'seed-v1',
                        'status' => 'success',
                        'suggested_type' => $serviceRequest->type?->value,
                        'suggested_priority' => $serviceRequest->priority->value,
                        'suggested_department_id' => $suggestedDepartment->id,
                        'summary' => "Development analysis for request {$number}.",
                        'confidence' => '0.9000',
                        'outcome' => 'submitted',
                    ],
                );

                if ($serviceRequest->ai_result_id !== $analysis->id) {
                    $serviceRequest->forceFill(['ai_result_id' => $analysis->id])->save();
                }
            }
        }

        foreach ([3, 4] as $studentOffset) {
            $student = $students[$studentOffset];
            $inputText = "Development analysis solved without a ticket for student {$studentOffset}.";

            AiResult::firstOrCreate(
                [
                    'student_id' => $student->id,
                    'input_text' => $inputText,
                ],
                [
                    'raw_response' => ['seeded' => true, 'solved' => true],
                    'parsed_data' => ['resolution' => 'self_service'],
                    'model' => 'development-seed',
                    'prompt_version' => 'seed-v1',
                    'status' => 'success',
                    'outcome' => 'solved',
                ],
            );
        }

        foreach ([
            'IT Support' => [
                'Account access guide',
                'Campus Wi-Fi troubleshooting',
                'Software installation procedure',
                'Device support checklist',
                'Password reset instructions',
            ],
            'Maintenance & Facilities' => [
                'Classroom maintenance request guide',
                'Facilities issue reporting',
                'Building access procedure',
            ],
        ] as $departmentName => $titles) {
            $department = $departments[$departmentName];
            $head = User::query()
                ->where('department_id', $department->id)
                ->where('role', UserRole::DEPARTMENT_HEAD->value)
                ->firstOrFail();

            foreach ($titles as $title) {
                $article = KnowledgeArticle::query()->firstOrNew(['title' => $title]);
                $article->fill([
                    'category_id' => null,
                    'content' => "Development knowledge article: {$title}.",
                    'is_published' => true,
                ]);
                $article->forceFill([
                    'department_id' => $department->id,
                    'created_by' => $article->created_by ?? $head->id,
                    'updated_by' => $head->id,
                    'sync_status' => KnowledgeArticleSyncStatus::NOT_SYNCED,
                ]);
                $article->save();
            }
        }
    }
}
