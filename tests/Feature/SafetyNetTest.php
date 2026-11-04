<?php

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RequestPriority;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\ListKnowledgeArticles;
use App\Filament\Admin\Resources\Requests\Pages\ListRequests;
use App\Filament\Admin\Resources\Requests\RequestResource;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\ChangeRequestStatus;
use App\Services\RedirectRequest;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses()->group('safety-net');

function safetyNetMakeRequest(
    User $requester,
    Department $department,
    string $title,
    RequestStatus $status = RequestStatus::NEW,
    ?Department $suggestedDepartment = null,
): ServiceRequest {
    return ServiceRequest::query()->forceCreate([
        'student_id' => $requester->id,
        'title' => $title,
        'description' => $title,
        'type' => 'issue',
        'priority' => 'medium',
        'status' => $status,
        'current_department_id' => $department->id,
        'ai_suggested_department_id' => $suggestedDepartment?->id,
    ]);
}

test('the MySQL test database guard rejects databases without the test suffix', function () {
    expect(fn () => Tests\TestCase::assertSafeTestDatabase('mysql', 'smart_services'))
        ->toThrow(RuntimeException::class);
});

test('department heads see only their own request list and cannot directly open another department request', function () {
    $departmentA = Department::create(['name' => 'IT Support']);
    $departmentB = Department::create(['name' => 'Student Affairs']);
    $headA = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $departmentA->id,
        'must_change_password' => false,
    ]);
    $headB = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $departmentB->id,
        'must_change_password' => false,
    ]);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $requestA = safetyNetMakeRequest($student, $departmentA, 'A request');
    $requestB = safetyNetMakeRequest($student, $departmentB, 'B request');

    Filament::setCurrentPanel('admin');

    $this->actingAs($headA);
    Livewire::test(ListRequests::class)
        ->assertCanSeeTableRecords([$requestA])
        ->assertCanNotSeeTableRecords([$requestB]);
    $this->get("/admin/requests/{$requestB->id}")
        ->assertStatus(404);

    $this->actingAs($headB);
    Livewire::test(ListRequests::class)
        ->assertCanSeeTableRecords([$requestB])
        ->assertCanNotSeeTableRecords([$requestA]);
    $this->get("/admin/requests/{$requestA->id}")
        ->assertStatus(404);
});

test('department heads cannot create or delete requests in the dashboard', function () {
    $department = Department::create(['name' => 'IT Support']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = safetyNetMakeRequest($student, $department, 'Protected request');

    expect(Gate::forUser($head)->allows('create', ServiceRequest::class))->toBeFalse()
        ->and(Gate::forUser($head)->allows('delete', $request))->toBeFalse()
        ->and(array_keys(RequestResource::getPages()))->not->toContain('create');
});

test('a valid status transition succeeds and writes one event', function () {
    $department = Department::create(['name' => 'IT Support']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = safetyNetMakeRequest($student, $department, 'In-progress request');

    $updated = app(ChangeRequestStatus::class)->handle($request, RequestStatus::IN_PROGRESS, $head);

    expect($updated->status)->toBe(RequestStatus::IN_PROGRESS)
        ->and(RequestEvent::query()->where('request_id', $request->id)->count())->toBe(1)
        ->and(RequestEvent::query()->where('request_id', $request->id)->value('event_type'))->toBe('status_changed');
});

test('an invalid status transition fails without changing the request or writing an event', function () {
    $department = Department::create(['name' => 'IT Support']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = safetyNetMakeRequest($student, $department, 'Non-closable request');

    expect(fn () => app(ChangeRequestStatus::class)->handle($request, RequestStatus::CLOSED, $head))
        ->toThrow(DomainException::class);

    expect($request->fresh()->status)->toBe(RequestStatus::NEW)
        ->and(RequestEvent::query()->where('request_id', $request->id)->count())->toBe(0);
});

test('redirect changes the current department, preserves the AI suggestion, and writes one event', function () {
    $sourceDepartment = Department::create(['name' => 'IT Support']);
    $targetDepartment = Department::create(['name' => 'Maintenance']);
    $suggestedDepartment = Department::create(['name' => 'Student Affairs']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $sourceDepartment->id,
    ]);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $category = Category::create([
        'department_id' => $sourceDepartment->id,
        'key' => 'network',
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
    ]);
    $request = safetyNetMakeRequest(
        $student,
        $sourceDepartment,
        'Redirectable request',
        suggestedDepartment: $suggestedDepartment,
    );
    $request->forceFill(['category_id' => $category->id])->save();

    $updated = app(RedirectRequest::class)->handle(
        $request,
        $targetDepartment->id,
        'Wrong department',
        $head,
    );
    $event = RequestEvent::query()->where('request_id', $request->id)->sole();

    expect($updated->current_department_id)->toBe($targetDepartment->id)
        ->and($updated->ai_suggested_department_id)->toBe($suggestedDepartment->id)
        ->and($updated->status)->toBe(RequestStatus::NEW)
        ->and($updated->category_id)->toBeNull()
        ->and($updated->type)->toBe(RequestType::ISSUE)
        ->and($updated->priority)->toBe(RequestPriority::MEDIUM)
        ->and($event->event_type)->toBe('redirected')
        ->and($event->from_value)->toBe((string) $sourceDepartment->id)
        ->and($event->to_value)->toBe((string) $targetDepartment->id)
        ->and($event->metadata)->toBe(['previous_category_id' => $category->id]);
});

test('knowledge article listing is scoped to the authenticated department', function () {
    $department = Department::create(['name' => 'IT Support']);
    $otherDepartment = Department::create(['name' => 'Student Affairs']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);
    $ownArticle = KnowledgeArticle::forceCreate([
        'department_id' => $department->id,
        'title' => 'Own department article',
        'content' => 'Own content',
    ]);
    $otherArticle = KnowledgeArticle::forceCreate([
        'department_id' => $otherDepartment->id,
        'title' => 'Other department article',
        'content' => 'Other content',
    ]);

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);

    Livewire::test(ListKnowledgeArticles::class)
        ->assertCanSeeTableRecords([$ownArticle])
        ->assertCanNotSeeTableRecords([$otherArticle]);
});
