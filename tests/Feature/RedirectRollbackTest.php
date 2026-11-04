<?php

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\RedirectRequest;
use Illuminate\Support\Facades\Event;

uses()->group('safety-net');

test('redirect rolls back request changes when audit event creation fails', function () {
    $sourceDepartment = Department::create(['name' => 'IT Support']);
    $targetDepartment = Department::create(['name' => 'Maintenance']);
    $suggestedDepartment = Department::create(['name' => 'Student Affairs']);
    $actor = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $sourceDepartment->id,
    ]);
    $serviceRequest = ServiceRequest::query()->forceCreate([
        'student_id' => $actor->id,
        'title' => 'Facilities issue',
        'description' => 'Request description',
        'type' => 'issue',
        'priority' => 'medium',
        'status' => RequestStatus::NEW,
        'current_department_id' => $sourceDepartment->id,
        'ai_suggested_department_id' => $suggestedDepartment->id,
    ]);

    $modelEvent = 'eloquent.creating: ' . RequestEvent::class;
    Event::listen($modelEvent, static function (): never {
        throw new RuntimeException('Simulated request-event creation failure.');
    });

    try {
        expect(fn () => app(RedirectRequest::class)->handle(
            $serviceRequest,
            $targetDepartment->id,
            'Redirect reason',
            $actor,
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($modelEvent);
    }

    $reloadedRequest = ServiceRequest::query()->findOrFail($serviceRequest->id);

    expect($reloadedRequest->status)->toBe(RequestStatus::NEW)
        ->and($reloadedRequest->current_department_id)->toBe($sourceDepartment->id)
        ->and($reloadedRequest->ai_suggested_department_id)->toBe($suggestedDepartment->id);

    $this->assertDatabaseCount('request_events', 0);
});
