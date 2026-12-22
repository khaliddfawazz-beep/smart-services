<?php

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;

function contractStudent(): User
{
    return User::factory()->create(['role' => UserRole::STUDENT]);
}

function contractRequest(User $student, Department $department, array $overrides = []): ServiceRequest
{
    return ServiceRequest::query()->forceCreate(array_merge([
        'student_id' => $student->id,
        'title' => 'Contract request',
        'description' => 'Contract test request description.',
        'status' => RequestStatus::NEW,
        'type' => RequestType::ISSUE,
        'priority' => RequestPriority::MEDIUM,
        'current_department_id' => $department->id,
        'department_assigned_at' => now(),
        'redirect_count' => 0,
    ], $overrides));
}

function contractEvent(ServiceRequest $request, array $overrides): RequestEvent
{
    return RequestEvent::query()->forceCreate(array_merge([
        'request_id' => $request->id,
        'event_type' => 'created',
        'is_internal' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

test('department directory returns only bilingual public fields ordered by id to students', function () {
    $later = Department::create(['name' => 'Student Affairs', 'description' => null]);
    $first = Department::create(['name' => 'IT Support', 'description' => 'Technology help']);
    $student = contractStudent();

    $response = $this->actingAs($student)->getJson('/api/departments');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [[
                'id',
                'slug',
                'name' => ['ar', 'en'],
                'description',
            ]],
        ])
        ->assertJsonPath('data.0.id', $later->id)
        ->assertJsonPath('data.1.id', $first->id)
        ->assertJsonPath('data.1.name.en', 'IT Support')
        ->assertJsonPath('data.1.name.ar', 'الدعم التقني')
        ->assertJsonPath('data.0.description', null);

    expect(array_keys($response->json('data.0')))->toBe(['id', 'slug', 'name', 'description']);
});

test('department directory denies guests and heads with stable error bodies', function () {
    $department = Department::create(['name' => 'IT Support']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);

    $this->getJson('/api/departments')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');

    $this->actingAs($head)->getJson('/api/departments')
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

test('department resource has the same shape in list detail and store responses', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = contractStudent();
    $request = contractRequest($student, $department);
    $listDepartment = $this->actingAs($student)->getJson('/api/requests')->json('data.0.department');
    $detailDepartment = $this->getJson("/api/requests/{$request->id}")->json('request.department');
    $storeResponse = $this->postJson('/api/requests', [
        'title' => 'New contract request',
        'description' => 'A newly submitted request.',
        'department_id' => $department->id,
    ]);

    $storeResponse->assertCreated();
    $storeDepartment = $storeResponse->json('request.department');

    expect(array_keys($listDepartment))->toBe(['id', 'slug', 'name'])
        ->and(array_keys($detailDepartment))->toBe(['id', 'slug', 'name'])
        ->and(array_keys($storeDepartment))->toBe(['id', 'slug', 'name'])
        ->and($listDepartment)->toBe($detailDepartment)
        ->and($detailDepartment)->toBe($storeDepartment);
});

test('category resource uses the same nested bilingual shape in request detail', function () {
    $department = Department::create(['name' => 'IT Support']);
    $category = Category::create([
        'department_id' => $department->id,
        'key' => 'network',
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $request = contractRequest(contractStudent(), $department, ['category_id' => $category->id]);

    $response = $this->actingAs(User::query()->findOrFail($request->student_id))
        ->getJson("/api/requests/{$request->id}");

    $response->assertOk()
        ->assertJsonPath('request.category.key', 'network')
        ->assertJsonPath('request.category.name.ar', 'الشبكة')
        ->assertJsonPath('request.category.name.en', 'Network');

    expect(array_keys($response->json('request.category')))->toBe(['key', 'name']);
});

test('timeline has public event codes and status codes in ascending order only', function () {
    $student = contractStudent();
    $firstDepartment = Department::create(['name' => 'IT Support']);
    $secondDepartment = Department::create(['name' => 'Student Affairs']);
    $actor = User::factory()->create(['role' => UserRole::DEPARTMENT_HEAD]);
    $request = contractRequest($student, $secondDepartment);

    contractEvent($request, [
        'event_type' => 'redirected',
        'from_value' => (string) $firstDepartment->id,
        'to_value' => (string) $secondDepartment->id,
        'reason' => 'NEVER PUBLIC REDIRECT REASON',
        'actor_id' => $actor->id,
        'created_at' => now()->subMinutes(2),
    ]);
    contractEvent($request, [
        'event_type' => 'status_changed',
        'from_value' => 'new',
        'to_value' => 'in_progress',
        'actor_id' => $actor->id,
        'created_at' => now()->subMinute(),
    ]);
    contractEvent($request, [
        'event_type' => 'created',
        'to_value' => 'new',
        'actor_id' => $student->id,
        'created_at' => now()->subMinutes(3),
    ]);
    contractEvent($request, [
        'event_type' => 'classification_changed',
        'reason' => 'NEVER PUBLIC CLASSIFICATION',
        'metadata' => ['private-marker' => 'HIDDEN CLASSIFICATION DATA'],
        'actor_id' => $actor->id,
    ]);
    contractEvent($request, [
        'event_type' => 'note',
        'reason' => 'INTERNAL NOTE NEVER PUBLIC MARKER',
        'is_internal' => true,
        'actor_id' => $actor->id,
    ]);

    $response = $this->actingAs($student)->getJson("/api/requests/{$request->id}");
    $response->assertOk();
    $json = json_encode($response->json(), JSON_THROW_ON_ERROR);
    $timeline = $response->json('request.timeline');

    expect(collect($timeline)->pluck('type')->all())->toBe(['created', 'redirected', 'status_changed'])
        ->and($timeline[0])->toMatchArray(['type' => 'created'])
        ->and($timeline[1])->toMatchArray([
            'type' => 'redirected',
            'from_department' => [
                'id' => $firstDepartment->id,
                'slug' => 'it_support',
                'name' => ['ar' => 'الدعم التقني', 'en' => 'IT Support'],
            ],
            'to_department' => [
                'id' => $secondDepartment->id,
                'slug' => 'student_affairs',
                'name' => ['ar' => 'شؤون الطلاب', 'en' => 'Student Affairs'],
            ],
        ])
        ->and($timeline[2])->toMatchArray(['type' => 'status_changed', 'to_status' => 'in_progress'])
        ->and($json)->not->toContain(
            'NEVER PUBLIC REDIRECT REASON',
            'NEVER PUBLIC CLASSIFICATION',
            'HIDDEN CLASSIFICATION DATA',
            'INTERNAL NOTE NEVER PUBLIC MARKER',
            $actor->name,
        );
});

test('public status change events are created with is_internal false', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = contractStudent();
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $request = contractRequest($student, $department);

    app(\App\Services\ChangeRequestStatus::class)->handle(
        $request,
        RequestStatus::IN_PROGRESS,
        $head,
    );

    expect(RequestEvent::query()->sole()->is_internal)->toBeFalse();
});

test('API errors are normalized and localized for every approved error category', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = contractStudent();
    $otherStudent = contractStudent();
    $ownedRequest = contractRequest($student, $department);

    $this->getJson('/api/requests', ['Accept-Language' => 'en'])
        ->assertUnauthorized()
        ->assertExactJson(['code' => 'unauthenticated', 'message' => 'Authentication is required.']);
    $this->getJson('/api/requests', ['Accept-Language' => ''])
        ->assertUnauthorized()
        ->assertExactJson(['code' => 'unauthenticated', 'message' => 'يجب تسجيل الدخول.']);

    $this->actingAs($student)->getJson("/api/requests/{$ownedRequest->id}", ['Accept-Language' => 'en']);
    $this->getJson('/api/requests/999999', ['Accept-Language' => 'en'])
        ->assertNotFound()
        ->assertExactJson(['code' => 'not_found', 'message' => 'The requested resource was not found.']);
    $this->getJson("/api/requests/{$ownedRequest->id}", ['Accept-Language' => 'en'])
        ->assertOk();
    $this->actingAs($otherStudent)->getJson("/api/requests/{$ownedRequest->id}", ['Accept-Language' => 'ar'])
        ->assertNotFound()
        ->assertExactJson(['code' => 'not_found', 'message' => 'المورد المطلوب غير موجود.']);

    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $this->actingAs($head)->getJson('/api/departments', ['Accept-Language' => 'en'])
        ->assertForbidden()
        ->assertExactJson(['code' => 'forbidden', 'message' => 'You are not allowed to perform this action.']);
    $this->actingAs($student)->getJson('/api/requests?group=wrong', ['Accept-Language' => 'en'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('message', 'The submitted data is invalid.')
        ->assertJsonPath('errors.group.0', 'The selected Group is invalid.');
    $this->getJson('/api/requests?group=wrong', ['Accept-Language' => 'ar'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.group.0', 'قيمة المجموعة المحددة غير صالحة.');
});

test('login errors are localized and use the invalid credentials code', function () {
    $payload = ['email' => 'missing@example.test', 'password' => 'incorrect'];

    $this->postJson('/api/login', $payload, ['Accept-Language' => 'en'])
        ->assertUnauthorized()
        ->assertExactJson(['code' => 'invalid_credentials', 'message' => 'The email or password is incorrect.']);
    $this->postJson('/api/login', $payload, ['Accept-Language' => 'ar'])
        ->assertUnauthorized()
        ->assertExactJson(['code' => 'invalid_credentials', 'message' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.']);
});

test('validation errors include localized field messages and use Arabic by default', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = contractStudent();
    $payload = [
        'title' => '',
        'description' => 'Valid enough description',
        'department_id' => $department->id,
    ];

    $this->actingAs($student)->postJson('/api/requests', $payload, ['Accept-Language' => 'en'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.title.0', 'The Title field is required.');
    $this->postJson('/api/requests', $payload, ['Accept-Language' => ''])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('message', 'البيانات المدخلة غير صالحة.')
        ->assertJsonPath('errors.title.0', 'حقل العنوان مطلوب.');
});

test('rate limit errors keep retry-after and have the localized JSON contract', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = contractStudent();
    $this->actingAs($student);

    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/requests', [
            'title' => "Request {$attempt}",
            'description' => 'Valid request description.',
            'department_id' => $department->id,
        ])->assertCreated();
    }

    $this->postJson('/api/requests', [
        'title' => 'Too many requests',
        'description' => 'Valid request description.',
        'department_id' => $department->id,
    ], ['Accept-Language' => 'en'])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertExactJson(['code' => 'too_many_requests', 'message' => 'Too many requests. Please try again later.']);
});

test('reusing an idempotency key with a different normalized payload returns a stable conflict error', function () {
    $department = Department::create(['name' => 'IT Support']);
    $student = contractStudent();
    $key = '67654eec-7d45-4bd0-8d58-4d1142c815e9';
    $body = [
        'title' => 'First title',
        'description' => 'The same description for retries.',
        'department_id' => $department->id,
    ];

    $this->actingAs($student)
        ->postJson('/api/requests', $body, ['Idempotency-Key' => $key])
        ->assertCreated();
    $this->postJson('/api/requests', array_replace($body, ['title' => 'Different title']), [
        'Idempotency-Key' => $key,
        'Accept-Language' => 'en',
    ])->assertUnprocessable()
        ->assertExactJson([
            'code' => 'idempotency_key_reused',
            'message' => 'This idempotency key was already used with a different request.',
        ]);
});

test('the same idempotency key and payload remains replayable and is scoped to the student', function () {
    $department = Department::create(['name' => 'IT Support']);
    $firstStudent = contractStudent();
    $secondStudent = contractStudent();
    $key = '67654eec-7d45-4bd0-8d58-4d1142c815e9';
    $body = [
        'title' => 'Same title',
        'description' => 'The same description for retries.',
        'department_id' => $department->id,
    ];

    $first = $this->actingAs($firstStudent)
        ->postJson('/api/requests', $body, ['Idempotency-Key' => $key])
        ->assertCreated();
    $this->postJson('/api/requests', $body, ['Idempotency-Key' => $key])
        ->assertOk()
        ->assertJsonPath('request.id', $first->json('request.id'));

    $this->actingAs($secondStudent)
        ->postJson('/api/requests', array_replace($body, ['title' => 'Other student title']), [
            'Idempotency-Key' => $key,
        ])
        ->assertCreated();

    expect(ServiceRequest::query()->count())->toBe(2);
});
