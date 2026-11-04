<?php

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\AddRequestNote;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

uses()->group('safety-net');

beforeEach(function () {
    $this->department = Department::create(['name' => 'IT Support']);
    $this->otherDepartment = Department::create(['name' => 'Student Affairs']);

    $this->head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->department->id,
    ]);
    $this->otherHead = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->otherDepartment->id,
    ]);

    $this->serviceRequest = ServiceRequest::query()->forceCreate([
        'student_id' => $this->head->id,
        'title' => 'Network access',
        'description' => 'Unable to connect',
        'type' => 'issue',
        'priority' => 'medium',
        'status' => 'new',
        'current_department_id' => $this->department->id,
        'ai_suggested_department_id' => $this->otherDepartment->id,
    ]);

    $this->requestEvent = RequestEvent::create([
        'request_id' => $this->serviceRequest->id,
        'event_type' => 'note',
        'reason' => 'Existing note',
        'actor_id' => $this->head->id,
    ]);
});

test('request event policy permits same-department reads but denies every mutation', function () {
    expect($this->head->can('viewAny', RequestEvent::class))->toBeTrue()
        ->and($this->head->can('view', $this->requestEvent))->toBeTrue()
        ->and($this->otherHead->can('view', $this->requestEvent))->toBeFalse()
        ->and($this->head->can('create', RequestEvent::class))->toBeFalse()
        ->and($this->head->can('update', $this->requestEvent))->toBeFalse()
        ->and($this->head->can('delete', $this->requestEvent))->toBeFalse()
        ->and($this->head->can('restore', $this->requestEvent))->toBeFalse()
        ->and($this->head->can('forceDelete', $this->requestEvent))->toBeFalse();
});

test('request event department scope only returns events for the authenticated head department', function () {
    $otherRequest = ServiceRequest::query()->forceCreate([
        'student_id' => $this->otherHead->id,
        'title' => 'Student affairs request',
        'description' => 'Request description',
        'type' => 'issue',
        'priority' => 'medium',
        'status' => 'new',
        'current_department_id' => $this->otherDepartment->id,
        'ai_suggested_department_id' => $this->otherDepartment->id,
    ]);
    $otherEvent = RequestEvent::create([
        'request_id' => $otherRequest->id,
        'event_type' => 'note',
        'reason' => 'Other department note',
        'actor_id' => $this->otherHead->id,
    ]);

    $this->actingAs($this->head);
    $eventIds = RequestEvent::query()->forCurrentDepartment()->pluck('id');

    expect($eventIds)->toContain($this->requestEvent->id)
        ->and($eventIds)->not->toContain($otherEvent->id);
});

test('request events reject direct model updates and deletes', function () {
    expect(fn () => $this->requestEvent->update(['reason' => 'Changed']))
        ->toThrow(LogicException::class)
        ->and(fn () => $this->requestEvent->delete())
        ->toThrow(LogicException::class);
});

test('add note defaults to internal visibility', function () {
    $event = app(AddRequestNote::class)->handle(
        $this->serviceRequest,
        $this->head,
        'Internal by default',
    );

    expect($event->is_internal)->toBeTrue();
});

test('a public note requires confirmation and stores visible status when confirmed', function () {
    expect(fn () => app(AddRequestNote::class)->handle(
        $this->serviceRequest,
        $this->head,
        'Public note',
        false,
    ))->toThrow(ValidationException::class);

    $event = app(AddRequestNote::class)->handle(
        $this->serviceRequest,
        $this->head,
        'Confirmed public note',
        false,
        true,
    );

    expect($event->is_internal)->toBeFalse();
});

test('a head from another department cannot add a note', function () {
    expect(fn () => app(AddRequestNote::class)->handle(
        $this->serviceRequest,
        $this->otherHead,
        'Unauthorized note',
    ))->toThrow(AuthorizationException::class);

    expect(RequestEvent::query()->where('reason', 'Unauthorized note')->exists())->toBeFalse();
});
