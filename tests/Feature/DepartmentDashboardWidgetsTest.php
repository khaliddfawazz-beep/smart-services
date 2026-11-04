<?php

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Filament\Admin\Widgets\DepartmentRequestStats;
use App\Filament\Admin\Widgets\LatestRequestsTable;
use App\Models\Department;
use App\Models\ServiceRequest;
use App\Models\User;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

uses()->group('safety-net');

test('dashboard widget data is isolated to the authenticated head department', function () {
    $departmentA = Department::create(['name' => 'IT Support']);
    $departmentB = Department::create(['name' => 'Student Affairs']);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $departmentA->id,
        'must_change_password' => false,
    ]);
    $student = User::factory()->create([
        'role' => UserRole::STUDENT,
        'department_id' => null,
    ]);

    $makeRequest = function (Department $department, User $requester, string $title, RequestStatus $status): ServiceRequest {
        return ServiceRequest::query()->forceCreate([
            'student_id' => $requester->id,
            'title' => $title,
            'description' => $title,
            'type' => 'issue',
            'priority' => 'medium',
            'status' => $status,
            'current_department_id' => $department->id,
        ]);
    };

    $newRequest = $makeRequest($departmentA, $student, 'A new today', RequestStatus::NEW);
    $makeRequest($departmentA, $student, 'A in progress', RequestStatus::IN_PROGRESS);
    $resolvedRequest = $makeRequest($departmentA, $student, 'A resolved', RequestStatus::RESOLVED);
    $resolvedRequest->forceFill(['resolved_at' => now()])->save();
    $staleResolvedRequest = $makeRequest($departmentA, $student, 'A old resolution', RequestStatus::RESOLVED);
    DB::table('requests')->where('id', $staleResolvedRequest->id)->update([
        'resolved_at' => now()->subWeeks(2),
        'updated_at' => now(),
    ]);

    foreach (range(1, 7) as $number) {
        $makeRequest($departmentB, $student, "B request {$number}", RequestStatus::NEW);
    }

    $this->actingAs($head);

    $statsMethod = new \ReflectionMethod(DepartmentRequestStats::class, 'getStats');
    $statsMethod->setAccessible(true);
    $stats = $statsMethod->invoke(new DepartmentRequestStats());

    expect(array_map(fn (Stat $stat): mixed => $stat->getValue(), $stats))
        ->toBe([4, 4, 1, 1]);

    $tableWidget = new LatestRequestsTable();
    $table = $tableWidget->table(Table::make($tableWidget));
    $latestRequests = $table->getQuery()->get();

    expect($latestRequests)->toHaveCount(4)
        ->and($latestRequests->pluck('title')->all())
        ->toContain('A new today', 'A in progress', 'A resolved', 'A old resolution')
        ->not->toContain('B request 1');
});
