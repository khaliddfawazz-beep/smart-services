<?php

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Filament\Admin\Widgets\DepartmentRequestStats;
use App\Filament\Admin\Widgets\LatestRequestsTable;
use App\Models\Department;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\AddRequestNote;
use App\Services\RedirectRequest;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses()->group('safety-net');

function workflowHead(Department $department): User
{
    return User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
}

function workflowRequest(Department $department, User $student, RequestStatus $status = RequestStatus::NEW): ServiceRequest
{
    return ServiceRequest::factory()->create([
        'student_id' => $student->id,
        'current_department_id' => $department->id,
        'status' => $status,
        'created_at' => now()->subDay(),
        'department_assigned_at' => now()->subDay(),
    ]);
}

test('redirect is allowed for new and in-progress requests and denied for resolved and closed requests', function () {
    $source = Department::factory()->create();
    $target = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = workflowHead($source);

    foreach ([RequestStatus::NEW, RequestStatus::IN_PROGRESS] as $status) {
        $request = workflowRequest($source, $student, $status);
        expect(fn () => app(RedirectRequest::class)->handle($request, $target->id, 'Wrong department', $head))
            ->not->toThrow(Throwable::class);
    }

    foreach ([RequestStatus::RESOLVED, RequestStatus::CLOSED] as $status) {
        $request = workflowRequest($source, $student, $status);
        expect(fn () => app(RedirectRequest::class)->handle($request, $target->id, 'Wrong department', $head))
            ->toThrow(DomainException::class);
    }
});

test('redirect updates assignment state and audit data without changing submission time, type, or priority', function () {
    $source = Department::factory()->create();
    $target = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = workflowHead($source);
    $request = ServiceRequest::factory()->create([
        'student_id' => $student->id,
        'current_department_id' => $source->id,
        'status' => RequestStatus::IN_PROGRESS,
        'created_at' => now()->subDays(3),
        'department_assigned_at' => now()->subDays(3),
        'redirect_count' => 1,
        'category_id' => null,
    ]);
    $createdAt = $request->created_at->copy();
    $oldUpdatedAt = $request->updated_at->copy();
    $oldAssignedAt = $request->department_assigned_at->copy();
    $type = $request->type;
    $priority = $request->priority;
    Carbon::setTestNow(now()->addMinute());

    try {
        $updated = app(RedirectRequest::class)->handle($request, $target->id, 'Wrong department', $head);
    } finally {
        Carbon::setTestNow();
    }

    expect($updated->status)->toBe(RequestStatus::NEW)
        ->and($updated->created_at->equalTo($createdAt))->toBeTrue()
        ->and($updated->updated_at->gt($oldUpdatedAt))->toBeTrue()
        ->and($updated->department_assigned_at->gt($oldAssignedAt))->toBeTrue()
        ->and($updated->redirect_count)->toBe(2)
        ->and($updated->category_id)->toBeNull()
        ->and($updated->type)->toBe($type)
        ->and($updated->priority)->toBe($priority);
});

test('the request policy and Filament actions deny redirects and notes based on status', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = workflowHead($department);
    $resolved = workflowRequest($department, $student, RequestStatus::RESOLVED);
    $closed = workflowRequest($department, $student, RequestStatus::CLOSED);

    expect(Gate::forUser($head)->allows('redirect', $resolved))->toBeFalse()
        ->and(Gate::forUser($head)->allows('redirect', $closed))->toBeFalse()
        ->and(Gate::forUser($head)->allows('addNote', $closed))->toBeFalse();

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);

    Livewire::test(\App\Filament\Admin\Resources\Requests\Pages\ListRequests::class)
        ->assertTableActionHidden('redirect', $resolved)
        ->assertTableActionHidden('redirect', $closed)
        ->assertTableActionHidden('addNote', $closed);
});

test('closed requests reject notes at the service layer', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = workflowHead($department);
    $closed = workflowRequest($department, $student, RequestStatus::CLOSED);

    expect(fn () => app(AddRequestNote::class)->handle($closed, $head, 'A note'))
        ->toThrow(DomainException::class);
});

test('redirected filtering and indicators use redirect_count', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = workflowHead($department);
    $redirected = workflowRequest($department, $student);
    $redirected->forceFill(['redirect_count' => 1])->save();
    $neverRedirected = workflowRequest($department, $student);

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);

    Livewire::test(\App\Filament\Admin\Resources\Requests\Pages\ListRequests::class)
        ->assertTableColumnExists('redirected_indicator', record: $redirected)
        ->assertTableFilterExists('redirected_only')
        ->filterTable('redirected_only')
        ->assertCanSeeTableRecords([$redirected])
        ->assertCanNotSeeTableRecords([$neverRedirected]);
});

test('latest requests are the five most recently assigned regardless of status or submission date', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = workflowHead($department);
    $requests = collect(range(1, 7))->map(fn (int $number): ServiceRequest => ServiceRequest::factory()->create([
        'student_id' => $student->id,
        'current_department_id' => $department->id,
        'status' => [RequestStatus::NEW, RequestStatus::CLOSED][($number - 1) % 2],
        'created_at' => now()->subDays($number),
        'department_assigned_at' => now()->subMinutes($number),
    ]));
    ServiceRequest::factory()->create([
        'student_id' => $student->id,
        'current_department_id' => $otherDepartment->id,
        'status' => RequestStatus::NEW,
        'department_assigned_at' => now(),
    ]);

    $this->actingAs($head);
    $widget = new LatestRequestsTable();
    $query = $widget->table(\Filament\Tables\Table::make($widget))->getQuery();

    expect($query->get()->pluck('id')->all())->toBe($requests->take(5)->pluck('id')->all());
});

test('dashboard renders registered department widgets for a department head', function () {
    $department = Department::factory()->create();
    $head = workflowHead($department);
    Filament::setCurrentPanel('admin');
    $this->actingAs($head);

    expect(Filament::getCurrentPanel()->getWidgets())
        ->toContain(DepartmentRequestStats::class, LatestRequestsTable::class);

    Livewire::test(Dashboard::class)
        ->assertSee(__('dashboard.latest_requests'))
        ->assertSee(__('dashboard.stats.received_today'));
});

test('received today counts assignment dates in the configured application timezone', function () {
    config(['app.timezone' => 'Asia/Damascus']);
    Carbon::setTestNow(Carbon::parse('2026-04-04 00:15:00', 'Asia/Damascus'));

    try {
        $department = Department::factory()->create();
        $student = User::factory()->create(['role' => UserRole::STUDENT]);
        $head = workflowHead($department);
        workflowRequest($department, $student, RequestStatus::NEW)->forceFill([
            'department_assigned_at' => Carbon::parse('2026-04-03 23:55:00', 'Asia/Damascus'),
        ])->save();
        workflowRequest($department, $student, RequestStatus::CLOSED)->forceFill([
            'department_assigned_at' => Carbon::parse('2026-04-04 00:05:00', 'Asia/Damascus'),
        ])->save();

        $this->actingAs($head);
        $method = new ReflectionMethod(DepartmentRequestStats::class, 'getStats');
        $method->setAccessible(true);

        expect($method->invoke(new DepartmentRequestStats())[1]->getValue())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});
