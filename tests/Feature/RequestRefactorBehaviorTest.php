<?php

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RoutingSource;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\ChangeRequestStatus;
use App\Services\RedirectRequest;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

uses()->group('safety-net');

function requestCategory(Department $department, string $key, bool $active = true): Category
{
    return Category::create([
        'department_id' => $department->id,
        'key' => $key,
        'name_ar' => "تصنيف {$key}",
        'name_en' => ucfirst($key),
        'is_active' => $active,
    ]);
}

test('a request rejects a category belonging to another department', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $category = requestCategory($otherDepartment, 'other-department');
    $request = ServiceRequest::factory()->make([
        'current_department_id' => $department->id,
        'category_id' => $category->id,
    ]);

    expect(fn () => $request->save())->toThrow(ValidationException::class);
});

test('a request rejects an inactive category', function () {
    $department = Department::factory()->create();
    $category = requestCategory($department, 'inactive', false);
    $request = ServiceRequest::factory()->make([
        'current_department_id' => $department->id,
        'category_id' => $category->id,
    ]);

    expect(fn () => $request->save())->toThrow(ValidationException::class);
});

test('a request cannot change departments while retaining its old category', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $category = requestCategory($department, 'department-change');
    $request = ServiceRequest::factory()->create([
        'current_department_id' => $department->id,
        'category_id' => $category->id,
    ]);

    $request->forceFill(['current_department_id' => $otherDepartment->id]);

    expect(fn () => $request->save())->toThrow(ValidationException::class);
});

test('a request can be created with a null type', function () {
    $request = ServiceRequest::factory()->create(['type' => null]);

    expect($request->type)->toBeNull();
});

test('redirect assigns the request to the new department and records the previous category without changing type or priority', function () {
    $department = Department::factory()->create();
    $targetDepartment = Department::factory()->create();
    $category = requestCategory($department, 'redirect-category');
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $request = ServiceRequest::factory()->create([
        'current_department_id' => $department->id,
        'category_id' => $category->id,
        'status' => RequestStatus::IN_PROGRESS,
        'type' => RequestType::INQUIRY,
        'priority' => RequestPriority::HIGH,
    ]);

    $updated = app(RedirectRequest::class)->handle(
        $request,
        $targetDepartment->id,
        'Incorrect assignment',
        $head,
    );
    $event = RequestEvent::query()->where('request_id', $request->id)->sole();

    expect($updated->status)->toBe(RequestStatus::NEW)
        ->and($updated->category_id)->toBeNull()
        ->and($updated->type)->toBe(RequestType::INQUIRY)
        ->and($updated->priority)->toBe(RequestPriority::HIGH)
        ->and($event->metadata)->toBe(['previous_category_id' => $category->id]);
});

test('status transitions set and clear resolution and closure timestamps', function () {
    $request = ServiceRequest::factory()->create(['status' => RequestStatus::IN_PROGRESS]);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $request->current_department_id,
    ]);

    $resolved = app(ChangeRequestStatus::class)->handle($request, RequestStatus::RESOLVED, $head);
    expect($resolved->resolved_at)->not->toBeNull()
        ->and($resolved->closed_at)->toBeNull();

    $closed = app(ChangeRequestStatus::class)->handle($resolved, RequestStatus::CLOSED, $head);
    expect($closed->resolved_at)->toBeNull()
        ->and($closed->closed_at)->not->toBeNull();
});

test('idempotency keys are unique per student and reusable by another student', function () {
    $firstStudent = User::factory()->create();
    $secondStudent = User::factory()->create();
    $key = 'same-student-key';
    ServiceRequest::factory()->create([
        'student_id' => $firstStudent->id,
        'idempotency_key' => $key,
    ]);

    expect(fn () => ServiceRequest::factory()->create([
        'student_id' => $firstStudent->id,
        'idempotency_key' => $key,
    ]))->toThrow(QueryException::class);

    $otherRequest = ServiceRequest::factory()->create([
        'student_id' => $secondStudent->id,
        'idempotency_key' => $key,
    ]);

    expect($otherRequest->student_id)->toBe($secondStudent->id);
});

test('request enum casts return enum instances and reject invalid values', function () {
    $request = ServiceRequest::factory()->create([
        'type' => RequestType::ISSUE,
        'priority' => RequestPriority::MEDIUM,
        'status' => RequestStatus::NEW,
    ]);
    $request->forceFill(['routing_source' => RoutingSource::AI])->save();

    expect($request->fresh()->type)->toBe(RequestType::ISSUE)
        ->and($request->fresh()->priority)->toBe(RequestPriority::MEDIUM)
        ->and($request->fresh()->status)->toBe(RequestStatus::NEW)
        ->and($request->fresh()->routing_source)->toBe(RoutingSource::AI)
        ->and(fn () => $request->setAttribute('priority', 'urgent'))->toThrow(ValueError::class);
});
