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
use Illuminate\Support\Facades\DB;

function readRequestStudent(): User
{
    return User::factory()->create([
        'role' => UserRole::STUDENT,
        'department_id' => null,
    ]);
}

function makeStudentRequest(User $student, Department $department, array $overrides = []): ServiceRequest
{
    return ServiceRequest::query()->forceCreate(array_merge([
        'student_id' => $student->id,
        'title' => 'My submitted request',
        'description' => 'This is a full request description.',
        'location' => 'Building A',
        'status' => RequestStatus::NEW,
        'type' => RequestType::ISSUE,
        'priority' => RequestPriority::MEDIUM,
        'current_department_id' => $department->id,
        'department_assigned_at' => now(),
        'redirect_count' => 0,
    ], $overrides));
}

function createRequestEvent(ServiceRequest $request, array $values): RequestEvent
{
    return RequestEvent::query()->forceCreate(array_merge([
        'request_id' => $request->id,
        'event_type' => 'created',
        'is_internal' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ], $values));
}

test('student request list includes only owned tickets and pagination metadata', function () {
    $student = readRequestStudent();
    $otherStudent = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);
    $ownRequest = makeStudentRequest($student, $department);
    makeStudentRequest($otherStudent, $department, ['title' => 'Another student request']);
    $unsupportedStatusRequestId = DB::table('requests')->insertGetId([
        'student_id' => $student->id,
        'title' => 'Unsupported status request',
        'description' => 'This status is not visible to students.',
        'current_department_id' => $department->id,
        'department_assigned_at' => now(),
        'redirect_count' => 0,
        'status' => 'routed',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $response = $this->actingAs($student)->getJson('/api/requests');

    $response->assertOk()
        ->assertJsonPath('data.0.id', $ownRequest->id)
        ->assertJsonPath('data.0.title', 'My submitted request')
        ->assertJsonPath('data.0.status', 'new')
        ->assertJsonPath('data.0.department.id', $department->id)
        ->assertJsonStructure([
            'data' => [[
                'id',
                'title',
                'status',
                'department' => ['id', 'name' => ['ar', 'en']],
                'created_at',
            ]],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta' => ['current_page', 'from', 'last_page', 'links', 'path', 'per_page', 'to', 'total'],
        ])
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 1);

    $this->getJson("/api/requests/{$unsupportedStatusRequestId}")->assertNotFound();

    expect(array_keys($response->json('data.0')))->toBe([
        'id',
        'title',
        'status',
        'department',
        'created_at',
    ]);
});

test('student request list is newest first and paginates at fifteen', function () {
    $student = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);

    foreach (range(1, 17) as $number) {
        makeStudentRequest($student, $department, [
            'title' => "Request {$number}",
            'created_at' => now()->addSeconds($number),
            'updated_at' => now()->addSeconds($number),
        ]);
    }

    $response = $this->actingAs($student)->getJson('/api/requests');

    $response->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('data.0.title', 'Request 17')
        ->assertJsonPath('data.14.title', 'Request 3')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 17);
});

test('student request list filters active and completed groups', function (string $group, array $statuses, array $excludedStatuses) {
    $student = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);

    foreach (RequestStatus::cases() as $status) {
        makeStudentRequest($student, $department, [
            'status' => $status,
            'title' => $status->value,
        ]);
    }

    $response = $this->actingAs($student)->getJson("/api/requests?group={$group}");

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('status')->all())->toEqualCanonicalizing($statuses)
        ->and(collect($response->json('data'))->pluck('status')->all())->not->toContain(...$excludedStatuses);
})->with([
    'active' => ['active', ['new', 'in_progress'], ['resolved', 'closed']],
    'completed' => ['completed', ['resolved', 'closed'], ['new', 'in_progress']],
]);

test('student request list rejects an unsupported group value', function () {
    $this->actingAs(readRequestStudent())
        ->getJson('/api/requests?group=archived')
        ->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['group']]);
});

test('student can read own ticket details with separate departments and category names', function () {
    $student = readRequestStudent();
    $currentDepartment = Department::create(['name' => 'Student Affairs']);
    $suggestedDepartment = Department::create(['name' => 'IT Support']);
    $category = Category::create([
        'department_id' => $currentDepartment->id,
        'key' => 'enrollment',
        'name_ar' => 'التسجيل',
        'name_en' => 'Enrollment',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $request = makeStudentRequest($student, $currentDepartment, [
        'title' => 'Enrollment support',
        'type' => RequestType::INQUIRY,
        'priority' => RequestPriority::HIGH,
        'category_id' => $category->id,
        'ai_suggested_department_id' => $suggestedDepartment->id,
        'redirect_count' => 2,
    ]);
    createRequestEvent($request, [
        'event_type' => 'created',
        'to_value' => 'new',
        'created_at' => now()->subMinutes(4),
    ]);
    createRequestEvent($request, [
        'event_type' => 'status_changed',
        'from_value' => 'new',
        'to_value' => 'in_progress',
        'is_internal' => false,
        'created_at' => now()->subMinutes(3),
    ]);
    createRequestEvent($request, [
        'event_type' => 'redirected',
        'from_value' => (string) $currentDepartment->id,
        'to_value' => (string) $currentDepartment->id,
        'created_at' => now()->subMinutes(2),
    ]);
    createRequestEvent($request, [
        'event_type' => 'note',
        'reason' => 'Visible note',
        'is_internal' => false,
        'created_at' => now()->subMinute(),
    ]);

    $response = $this->actingAs($student)->getJson("/api/requests/{$request->id}");

    $response->assertOk()
        ->assertJsonPath('request.id', $request->id)
        ->assertJsonPath('request.status', 'new')
        ->assertJsonPath('request.type', 'inquiry')
        ->assertJsonPath('request.priority', 'high')
        ->assertJsonPath('request.category.key', 'enrollment')
        ->assertJsonPath('request.category.name.ar', 'التسجيل')
        ->assertJsonPath('request.category.name.en', 'Enrollment')
        ->assertJsonPath('request.attachment', null)
        ->assertJsonPath('request.department.id', $currentDepartment->id)
        ->assertJsonPath('request.department.slug', 'student_affairs')
        ->assertJsonPath('request.department.name.en', 'Student Affairs')
        ->assertJsonPath('request.suggested_department.id', $suggestedDepartment->id)
        ->assertJsonPath('request.suggested_department.slug', 'it_support')
        ->assertJsonPath('request.suggested_department.name.en', 'IT Support')
        ->assertJsonPath('request.redirect_count', 2)
        ->assertJsonPath('request.timeline.1.to_status', 'in_progress');

    expect(array_keys($response->json()))->toBe(['request'])
        ->and(array_keys($response->json('request')))->toBe([
            'id',
            'title',
            'description',
            'location',
            'status',
            'department',
            'suggested_department',
            'type',
            'category',
            'attachment',
            'priority',
            'created_at',
            'updated_at',
            'redirect_count',
            'timeline',
        ])
        ->and(array_keys($response->json('request.category')))->toBe(['key', 'name'])
        ->and(array_keys($response->json('request.department')))->toBe(['id', 'slug', 'name'])
        ->and(array_keys($response->json('request.timeline.0')))->toBe(['type', 'created_at'])
        ->and(array_keys($response->json('request.timeline.1')))->toBe(['type', 'to_status', 'created_at'])
        ->and(array_keys($response->json('request.timeline.2')))->toBe([
            'type', 'from_department', 'to_department', 'created_at',
        ])
        ->and(array_keys($response->json('request.timeline.3')))->toBe(['type', 'message', 'created_at'])
        ->and($response->json('request.suggested_department.id'))->not->toBe($response->json('request.department.id'));
});

test('student detail timeline exposes public notes and redirect departments but no private content or actors', function () {
    $student = readRequestStudent();
    $actor = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'name' => 'PRIVATE ACTOR NAME MARKER',
    ]);
    $fromDepartment = Department::create(['name' => 'IT Support']);
    $toDepartment = Department::create(['name' => 'Student Affairs']);
    $request = makeStudentRequest($student, $toDepartment);
    createRequestEvent($request, [
        'event_type' => 'created',
        'to_value' => 'new',
        'created_at' => now()->subMinutes(4),
    ]);
    createRequestEvent($request, [
        'event_type' => 'note',
        'reason' => 'Visible student note',
        'actor_id' => $actor->id,
        'is_internal' => false,
        'created_at' => now()->subMinutes(3),
    ]);
    createRequestEvent($request, [
        'event_type' => 'status_changed',
        'from_value' => 'new',
        'to_value' => 'in_progress',
        'actor_id' => $actor->id,
        'is_internal' => false,
        'created_at' => now()->subMinutes(2),
    ]);
    createRequestEvent($request, [
        'event_type' => 'note',
        'reason' => 'INTERNAL NOTE SECRET MARKER',
        'actor_id' => $actor->id,
        'is_internal' => true,
    ]);
    createRequestEvent($request, [
        'event_type' => 'redirected',
        'from_value' => (string) $fromDepartment->id,
        'to_value' => (string) $toDepartment->id,
        'reason' => 'PRIVATE REDIRECT REASON MARKER',
        'actor_id' => $actor->id,
        'is_internal' => false,
    ]);
    createRequestEvent($request, [
        'event_type' => 'classification_changed',
        'metadata' => ['changes' => ['priority' => ['old' => 'low', 'new' => 'high']]],
        'reason' => 'CLASSIFICATION SECRET MARKER',
        'actor_id' => $actor->id,
        'is_internal' => false,
    ]);

    $response = $this->actingAs($student)->getJson("/api/requests/{$request->id}");
    $response->assertOk();
    $json = json_encode($response->json(), JSON_THROW_ON_ERROR);

    expect($json)->toContain('Visible student note')
        ->not->toContain(
            'INTERNAL NOTE SECRET MARKER',
            'PRIVATE REDIRECT REASON MARKER',
            'PRIVATE ACTOR NAME MARKER',
            'CLASSIFICATION SECRET MARKER',
        );

    $timeline = $response->json('request.timeline');
    expect($timeline)->toHaveCount(4)
        ->and(collect($timeline)->pluck('type')->all())->toBe([
            'created',
            'note',
            'status_changed',
            'redirected',
        ])
        ->and($timeline[1])->toMatchArray([
            'type' => 'note',
            'message' => 'Visible student note',
        ])
        ->and($timeline[3])->toMatchArray([
            'type' => 'redirected',
            'from_department' => [
                'id' => $fromDepartment->id,
                'slug' => 'it_support',
                'name' => ['ar' => 'الدعم التقني', 'en' => 'IT Support'],
            ],
            'to_department' => [
                'id' => $toDepartment->id,
                'slug' => 'student_affairs',
                'name' => ['ar' => 'شؤون الطلاب', 'en' => 'Student Affairs'],
            ],
        ])
        ->and(array_keys($timeline[0]))->toBe(['type', 'created_at'])
        ->and(array_keys($timeline[1]))->toBe(['type', 'message', 'created_at'])
        ->and(array_keys($timeline[2]))->toBe(['type', 'to_status', 'created_at'])
        ->and(array_keys($timeline[3]))->toBe([
            'type',
            'from_department',
            'to_department',
            'created_at',
        ]);
});

test('a student cannot read another students ticket', function () {
    $owner = readRequestStudent();
    $otherStudent = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);
    $request = makeStudentRequest($owner, $department);

    $this->actingAs($otherStudent)
        ->getJson("/api/requests/{$request->id}")
        ->assertNotFound();
});

test('guest and department head cannot read student requests', function () {
    $student = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);
    $request = makeStudentRequest($student, $department);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);

    $this->getJson('/api/requests')->assertUnauthorized();
    $this->getJson("/api/requests/{$request->id}")->assertUnauthorized();
    $this->actingAs($head)->getJson('/api/requests')->assertForbidden();
    $this->getJson("/api/requests/{$request->id}")->assertForbidden();
});

test('request list eager loading keeps database query count constant as the list grows', function () {
    $student = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);

    foreach (range(1, 3) as $number) {
        makeStudentRequest($student, $department, ['title' => "Request {$number}"]);
    }

    DB::connection()->enableQueryLog();
    $this->actingAs($student)->getJson('/api/requests')->assertOk();
    $smallListQueryCount = count(DB::connection()->getQueryLog());

    foreach (range(4, 25) as $number) {
        makeStudentRequest($student, $department, ['title' => "Request {$number}"]);
    }

    DB::connection()->flushQueryLog();
    $this->getJson('/api/requests')->assertOk();
    $largeListQueryCount = count(DB::connection()->getQueryLog());

    expect($largeListQueryCount)->toBe($smallListQueryCount);
});

test('student read policy allows only the owning student to view a ticket', function () {
    $owner = readRequestStudent();
    $otherStudent = readRequestStudent();
    $department = Department::create(['name' => 'IT Support']);
    $request = makeStudentRequest($owner, $department);

    expect($owner->can('view', $request))->toBeTrue()
        ->and($otherStudent->can('view', $request))->toBeFalse();
});
