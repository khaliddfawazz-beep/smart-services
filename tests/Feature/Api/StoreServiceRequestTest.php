<?php

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RoutingSource;
use App\Enums\UserRole;
use App\Filament\Admin\Widgets\DepartmentRequestStats;
use App\Filament\Admin\Widgets\LatestRequestsTable;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

function serviceRequestPayload(Department $department): array
{
    return [
        'title' => '  Broken classroom projector  ',
        'description' => '  The projector does not turn on in room 204.  ',
        'location' => '  Room 204  ',
        'department_id' => " {$department->id} ",
    ];
}

function createRequestStudent(): User
{
    return User::factory()->create([
        'role' => UserRole::STUDENT,
        'department_id' => null,
    ]);
}

function createRequestAnalysis(User $student, array $overrides = []): AiResult
{
    return AiResult::factory()->create([
        'student_id' => $student->id,
        'rag_status' => 'answered',
        'suggested_type' => RequestType::ISSUE->value,
        'suggested_priority' => RequestPriority::HIGH->value,
        'summary' => 'Stored analysis summary.',
        ...$overrides,
    ]);
}

test('a student submission creates a ticket and one public created event', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();

    $response = $this->actingAs($student)
        ->postJson('/api/requests', serviceRequestPayload($department));

    $response->assertCreated()
        ->assertJsonPath('request.title', 'Broken classroom projector')
        ->assertJsonPath('request.description', 'The projector does not turn on in room 204.')
        ->assertJsonPath('request.location', 'Room 204')
        ->assertJsonPath('request.status', 'new')
        ->assertJsonPath('request.department.id', $department->id)
        ->assertJsonPath('request.department.name.ar', 'الدعم التقني')
        ->assertJsonPath('request.department.name.en', 'IT Support');

    $request = ServiceRequest::query()->sole();
    $event = RequestEvent::query()->sole();

    expect($request->student_id)->toBe($student->id)
        ->and($request->current_department_id)->toBe($department->id)
        ->and($request->status)->toBe(RequestStatus::NEW)
        ->and($request->department_assigned_at)->not->toBeNull()
        ->and($request->routing_source)->toBe(RoutingSource::STUDENT_MANUAL)
        ->and($request->type)->toBeNull()
        ->and($request->priority)->toBe(RequestPriority::MEDIUM)
        ->and($request->ai_suggested_department_id)->toBeNull()
        ->and($request->ai_summary)->toBeNull()
        ->and($request->ai_result_id)->toBeNull()
        ->and($request->category_id)->toBeNull()
        ->and($request->redirect_count)->toBe(0)
        ->and($event->request_id)->toBe($request->id)
        ->and($event->event_type)->toBe('created')
        ->and($event->actor_id)->toBe($student->id)
        ->and($event->is_internal)->toBeFalse();
});

test('submission validation reports each invalid field in the auth API format', function (array $payload, string $field) {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();

    $this->actingAs($student)
        ->postJson('/api/requests', array_merge(serviceRequestPayload($department), $payload))
        ->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => [$field]]);
})->with([
    'missing title' => [['title' => ''], 'title'],
    'missing description' => [['description' => ''], 'description'],
    'short description' => [['description' => 'Too short'], 'description'],
    'unknown department' => [['department_id' => 999999], 'department_id'],
]);

test('submission ignores client-controlled ticket fields', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $otherStudent = createRequestStudent();
    $otherDepartment = Department::create(['name' => 'Student Affairs']);

    $this->actingAs($student)
        ->postJson('/api/requests', array_merge(serviceRequestPayload($department), [
            'student_id' => $otherStudent->id,
            'status' => 'closed',
            'type' => 'inquiry',
            'priority' => 'high',
            'category_id' => 1,
            'routing_source' => 'ai',
            'ai_suggested_department_id' => $otherDepartment->id,
            'ai_summary' => 'forged summary',
            'ai_result_id' => 1,
            'redirect_count' => 99,
        ]))
        ->assertCreated();

    $request = ServiceRequest::query()->sole();
    expect($request->student_id)->toBe($student->id)
        ->and($request->status)->toBe(RequestStatus::NEW)
        ->and($request->type)->toBeNull()
        ->and($request->priority)->toBe(RequestPriority::MEDIUM)
        ->and($request->routing_source)->toBe(RoutingSource::STUDENT_MANUAL)
        ->and($request->ai_suggested_department_id)->toBeNull()
        ->and($request->ai_summary)->toBeNull()
        ->and($request->ai_result_id)->toBeNull()
        ->and($request->category_id)->toBeNull()
        ->and($request->redirect_count)->toBe(0);
});

test('submission links stored analysis values and prefills matching active classifications', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $category = Category::create([
        'department_id' => $department->id,
        'key' => 'network_help',
        'name_en' => 'Network help',
        'name_ar' => 'مساعدة الشبكة',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $analysis = createRequestAnalysis($student, [
        'suggested_department_id' => $department->id,
        'suggested_category_id' => $category->id,
        'summary' => 'Stored analysis summary.',
        'confidence' => '0.9876',
    ]);

    $this->actingAs($student)
        ->postJson('/api/requests', array_merge(serviceRequestPayload($department), [
            'analysis_id' => $analysis->id,
            'ai_result_id' => 9999,
            'ai_suggested_department_id' => 9999,
            'ai_summary' => 'Forged summary.',
            'routing_source' => 'student_manual',
            'type' => 'inquiry',
            'priority' => 'low',
            'category_id' => 9999,
        ]))
        ->assertCreated();

    $request = ServiceRequest::query()->sole();
    expect($request->ai_result_id)->toBe($analysis->id)
        ->and($request->ai_suggested_department_id)->toBe($department->id)
        ->and($request->ai_summary)->toBe('Stored analysis summary.')
        ->and($request->routing_source)->toBe(RoutingSource::AI)
        ->and($request->type)->toBe(RequestType::ISSUE)
        ->and($request->priority)->toBe(RequestPriority::HIGH)
        ->and($request->category_id)->toBe($category->id)
        ->and($analysis->fresh()->outcome)->toBe('submitted');

    $detail = $this->getJson("/api/requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('request.suggested_department.id', $department->id);
    $serializedDetail = strtolower(json_encode($detail->json(), JSON_THROW_ON_ERROR));
    expect($serializedDetail)->not->toContain('confidence')
        ->not->toContain('score')
        ->not->toContain('0.9876');
});

test('a different department keeps stored suggestions but does not prefill classification', function () {
    $suggestedDepartment = Department::create(['name' => 'IT Support']);
    $chosenDepartment = Department::create(['name' => 'Student Affairs']);
    $student = createRequestStudent();
    $analysis = createRequestAnalysis($student, [
        'suggested_department_id' => $suggestedDepartment->id,
        'suggested_category_id' => Category::create([
            'department_id' => $suggestedDepartment->id,
            'key' => 'network_help',
            'name_en' => 'Network help',
            'name_ar' => 'مساعدة الشبكة',
            'is_active' => true,
            'sort_order' => 1,
        ])->id,
    ]);

    $this->actingAs($student)
        ->postJson('/api/requests', [
            ...serviceRequestPayload($chosenDepartment),
            'analysis_id' => $analysis->id,
        ])
        ->assertCreated();

    $request = ServiceRequest::query()->sole();
    expect($request->ai_result_id)->toBe($analysis->id)
        ->and($request->ai_suggested_department_id)->toBe($suggestedDepartment->id)
        ->and($request->ai_summary)->toBe('Stored analysis summary.')
        ->and($request->routing_source)->toBe(RoutingSource::STUDENT_MANUAL)
        ->and($request->type)->toBeNull()
        ->and($request->priority)->toBe(RequestPriority::MEDIUM)
        ->and($request->category_id)->toBeNull()
        ->and($analysis->fresh()->outcome)->toBe('submitted');
});

test('manual-mode analyses are not marked as AI-routed', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $analysis = createRequestAnalysis($student, [
        'mode' => 'manual',
        'suggested_department_id' => $department->id,
    ]);

    $this->actingAs($student)
        ->postJson('/api/requests', [
            ...serviceRequestPayload($department),
            'analysis_id' => $analysis->id,
        ])
        ->assertCreated();

    expect(ServiceRequest::query()->sole()->routing_source)->toBe(RoutingSource::STUDENT_MANUAL);
});

test('invalid stored classifications stay at the request defaults', function () {
    $department = Department::create(['name' => 'IT Support']);
    $otherDepartment = Department::create(['name' => 'Student Affairs']);
    $student = createRequestStudent();
    $foreignCategory = Category::create([
        'department_id' => $otherDepartment->id,
        'key' => 'other_network_help',
        'name_en' => 'Other network help',
        'name_ar' => 'مساعدة شبكة أخرى',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $inactiveCategory = Category::create([
        'department_id' => $department->id,
        'key' => 'inactive_network_help',
        'name_en' => 'Inactive network help',
        'name_ar' => 'مساعدة شبكة غير نشطة',
        'is_active' => false,
        'sort_order' => 2,
    ]);

    foreach ([$foreignCategory, $inactiveCategory] as $index => $category) {
        $analysis = createRequestAnalysis($student, [
            'suggested_department_id' => $department->id,
            'suggested_category_id' => $category->id,
            'suggested_type' => 'unknown-type',
            'suggested_priority' => 'urgent',
        ]);

        $this->actingAs($student)
            ->postJson('/api/requests', [
                ...serviceRequestPayload($department),
                'title' => "Invalid classification {$index}",
                'analysis_id' => $analysis->id,
            ])
            ->assertCreated();
    }

    $requests = ServiceRequest::query()->orderBy('id')->get();
    expect($requests)->toHaveCount(2);
    foreach ($requests as $request) {
        expect($request->routing_source)->toBe(RoutingSource::AI)
            ->and($request->type)->toBeNull()
            ->and($request->priority)->toBe(RequestPriority::MEDIUM)
            ->and($request->category_id)->toBeNull();
    }
});

test('invalid analysis links are validation errors and create no additional request', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $otherStudent = createRequestStudent();

    foreach (['other_student', 'solved', 'linked', 'expired', 'unknown'] as $case) {
        $analysis = match ($case) {
            'other_student' => createRequestAnalysis($otherStudent, [
                'suggested_department_id' => $department->id,
            ]),
            'solved' => createRequestAnalysis($student, [
                'outcome' => 'solved',
                'suggested_department_id' => $department->id,
            ]),
            'linked' => createRequestAnalysis($student, [
                'suggested_department_id' => $department->id,
            ]),
            'expired' => createRequestAnalysis($student, [
                'created_at' => now()->subHours(25),
                'suggested_department_id' => $department->id,
            ]),
            default => null,
        };

        if ($case === 'linked') {
            ServiceRequest::factory()->create([
                'student_id' => $student->id,
                'current_department_id' => $department->id,
                'ai_result_id' => $analysis->id,
            ]);
        }

        $before = ServiceRequest::query()->count();
        $response = $this->actingAs($student)
            ->postJson('/api/requests', [
                ...serviceRequestPayload($department),
                'analysis_id' => $case === 'unknown' ? 999999 : $analysis->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['analysis_id']]);

        expect($response->json('errors.analysis_id'))->not->toBeEmpty()
            ->and(ServiceRequest::query()->count())->toBe($before);
    }
});

test('analysis idempotency replay returns the original request without changing either analysis', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $analysis = createRequestAnalysis($student, [
        'suggested_department_id' => $department->id,
    ]);
    $differentAnalysis = createRequestAnalysis($student, [
        'suggested_department_id' => $department->id,
    ]);
    $payload = [
        ...serviceRequestPayload($department),
        'analysis_id' => $analysis->id,
    ];
    $key = 'f51f44a1-d5c9-4c65-99cf-3660036f3302';

    $first = $this->actingAs($student)
        ->postJson('/api/requests', $payload, ['Idempotency-Key' => $key])
        ->assertCreated();
    $replay = $this->postJson('/api/requests', $payload, ['Idempotency-Key' => $key])
        ->assertOk()
        ->assertJsonPath('request.id', $first->json('request.id'));

    expect(ServiceRequest::query()->count())->toBe(1)
        ->and(RequestEvent::query()->count())->toBe(1)
        ->and($analysis->fresh()->outcome)->toBe('submitted')
        ->and($differentAnalysis->fresh()->outcome)->toBeNull();

    $this->postJson('/api/requests', [
        ...serviceRequestPayload($department),
        'analysis_id' => $differentAnalysis->id,
    ], ['Idempotency-Key' => $key])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'idempotency_key_reused');

    expect(ServiceRequest::query()->count())->toBe(1)
        ->and($differentAnalysis->fresh()->outcome)->toBeNull()
        ->and($replay->json('request.id'))->toBe($first->json('request.id'));
});

test('only students may create through the request policy and heads cannot submit', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);

    expect(Gate::forUser($student)->allows('create', ServiceRequest::class))->toBeTrue()
        ->and(Gate::forUser($head)->allows('create', ServiceRequest::class))->toBeFalse();

    $this->actingAs($head)
        ->postJson('/api/requests', serviceRequestPayload($department))
        ->assertForbidden();

    expect(ServiceRequest::query()->count())->toBe(0);
});

test('guests cannot submit requests', function () {
    $department = Department::create(['name' => 'IT Support']);

    $this->postJson('/api/requests', serviceRequestPayload($department))
        ->assertUnauthorized();
});

test('an idempotency key returns the existing request for the same student', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $key = 'f51f44a1-d5c9-4c65-99cf-3660036f3302';

    $firstResponse = $this->actingAs($student)
        ->postJson('/api/requests', serviceRequestPayload($department), ['Idempotency-Key' => $key]);
    $secondResponse = $this->postJson('/api/requests', serviceRequestPayload($department), ['Idempotency-Key' => $key]);

    $firstResponse->assertCreated();
    $secondResponse->assertOk()->assertJsonPath('request.id', $firstResponse->json('request.id'));

    expect(ServiceRequest::query()->count())->toBe(1)
        ->and(RequestEvent::query()->count())->toBe(1);
});

test('idempotent request retries remain compatible with hashes written before analysis links', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $payload = serviceRequestPayload($department);

    foreach ([
        'f51f44a1-d5c9-4c65-99cf-3660036f3302' => true,
        'f51f44a1-d5c9-4c65-99cf-3660036f3303' => false,
    ] as $key => $includeAttachmentId) {
        $first = $this->actingAs($student)
            ->postJson('/api/requests', $payload, ['Idempotency-Key' => $key])
            ->assertCreated();
        $legacyPayload = [
            'title' => trim($payload['title']),
            'description' => trim($payload['description']),
            'location' => trim($payload['location']),
            'department_id' => $department->id,
        ];
        if ($includeAttachmentId) {
            $legacyPayload['attachment_id'] = null;
        }

        DB::table('requests')
            ->where('id', $first->json('request.id'))
            ->update([
                'idempotency_payload_hash' => hash(
                    'sha256',
                    json_encode($legacyPayload, JSON_THROW_ON_ERROR),
                ),
            ]);

        $this->postJson('/api/requests', $payload, ['Idempotency-Key' => $key])
            ->assertOk()
            ->assertJsonPath('request.id', $first->json('request.id'));
    }

    expect(ServiceRequest::query()->count())->toBe(2)
        ->and(RequestEvent::query()->count())->toBe(2);
});

test('the same idempotency key is independent between students', function () {
    $department = Department::create(['name' => 'IT Support']);
    $firstStudent = createRequestStudent();
    $secondStudent = createRequestStudent();
    $key = 'f51f44a1-d5c9-4c65-99cf-3660036f3302';

    $this->actingAs($firstStudent)
        ->postJson('/api/requests', serviceRequestPayload($department), ['Idempotency-Key' => $key])
        ->assertCreated();
    $this->actingAs($secondStudent)
        ->postJson('/api/requests', serviceRequestPayload($department), ['Idempotency-Key' => $key])
        ->assertCreated();

    expect(ServiceRequest::query()->count())->toBe(2)
        ->and(RequestEvent::query()->count())->toBe(2);
});

test('a malformed idempotency key is a validation error', function () {
    $department = Department::create(['name' => 'IT Support']);

    $this->actingAs(createRequestStudent())
        ->postJson('/api/requests', serviceRequestPayload($department), ['Idempotency-Key' => 'not-a-uuid'])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['idempotency_key']]);
});

test('a failed created event rolls back the ticket', function () {
    $department = Department::create(['name' => 'IT Support']);

    RequestEvent::creating(fn (): bool => false);

    $this->actingAs(createRequestStudent())
        ->postJson('/api/requests', serviceRequestPayload($department))
        ->assertServerError();

    expect(DB::table('requests')->count())->toBe(0)
        ->and(DB::table('request_events')->count())->toBe(0);
});

test('a failed created event rolls back the linked analysis outcome', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $analysis = createRequestAnalysis($student, [
        'suggested_department_id' => $department->id,
    ]);

    RequestEvent::creating(fn (): bool => false);

    $this->actingAs($student)
        ->postJson('/api/requests', [
            ...serviceRequestPayload($department),
            'analysis_id' => $analysis->id,
        ])
        ->assertServerError();

    expect(DB::table('requests')->count())->toBe(0)
        ->and(DB::table('request_events')->count())->toBe(0)
        ->and($analysis->fresh()->outcome)->toBeNull();
});

test('a new request is visible only to its department head and counts as received today', function () {
    $department = Department::create(['name' => 'IT Support']);
    $otherDepartment = Department::create(['name' => 'Student Affairs']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
    $otherHead = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $otherDepartment->id,
        'must_change_password' => false,
    ]);
    $this->actingAs(createRequestStudent())
        ->postJson('/api/requests', serviceRequestPayload($department))
        ->assertCreated();
    $request = ServiceRequest::query()->sole();

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);
    $statsMethod = new ReflectionMethod(DepartmentRequestStats::class, 'getStats');
    $statsMethod->setAccessible(true);
    $stats = $statsMethod->invoke(new DepartmentRequestStats);

    expect(array_map(fn (Stat $stat): mixed => $stat->getValue(), $stats)[1])->toBe(1);

    $this->actingAs($otherHead);
    $stats = $statsMethod->invoke(new DepartmentRequestStats);
    expect(array_map(fn (Stat $stat): mixed => $stat->getValue(), $stats)[0])->toBe(0)
        ->and(array_map(fn (Stat $stat): mixed => $stat->getValue(), $stats)[1])->toBe(0);

    $latestRequestsTable = new LatestRequestsTable;
    $otherDepartmentRequests = $latestRequestsTable->table(Table::make($latestRequestsTable))
        ->getQuery()
        ->pluck('id')
        ->all();
    expect($otherDepartmentRequests)->not->toContain($request->id);

    $this->actingAs($head);
    $departmentRequests = $latestRequestsTable->table(Table::make($latestRequestsTable))
        ->getQuery()
        ->pluck('id')
        ->all();
    expect($departmentRequests)->toContain($request->id);
});

test('request submission is limited to ten requests per hour per student', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = createRequestStudent();
    $this->actingAs($student);

    foreach (range(1, 10) as $number) {
        $this->postJson('/api/requests', array_merge(serviceRequestPayload($department), [
            'title' => "Request {$number}",
        ]))->assertCreated();
    }

    $this->postJson('/api/requests', serviceRequestPayload($department))
        ->assertTooManyRequests()
        ->assertJsonStructure(['message']);
});

test('request resource contains only the documented student-facing fields', function () {
    $department = Department::create(['name' => 'IT Support']);

    $response = $this->actingAs(createRequestStudent())
        ->postJson('/api/requests', serviceRequestPayload($department));

    expect(array_keys($response->json()))->toBe(['request'])
        ->and(array_keys($response->json('request')))->toBe([
            'id',
            'title',
            'description',
            'location',
            'status',
            'department',
            'created_at',
        ])
        ->and(array_keys($response->json('request.department')))->toBe(['id', 'slug', 'name'])
        ->and(array_keys($response->json('request.department.name')))->toBe(['ar', 'en'])
        ->and($response->json('request.status'))->toBe('new')
        ->and($response->json('request.created_at'))->toBe(
            ServiceRequest::query()->sole()->created_at->toISOString(),
        );
});
