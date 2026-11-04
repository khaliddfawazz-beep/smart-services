<?php

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\Requests\Pages\ViewRequest;
use App\Filament\Admin\Resources\Requests\RequestResource;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses()->group('safety-net');

function requestViewHead(Department $department): User
{
    return User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
}

function requestViewRecord(Department $department, User $student, array $attributes = []): ServiceRequest
{
    return ServiceRequest::factory()->create(array_merge([
        'student_id' => $student->id,
        'current_department_id' => $department->id,
        'status' => RequestStatus::NEW,
        'title' => 'Broken classroom projector',
        'description' => "Projector does not start.\nPlease inspect it.",
    ], $attributes));
}

function renderRequestView(ServiceRequest $request, User $head)
{
    Filament::setCurrentPanel('admin');
    test()->actingAs($head);

    return Livewire::test(ViewRequest::class, ['record' => $request->getRouteKey()]);
}

test('department head sees request details and limited student information', function () {
    app()->setLocale('en');
    $department = Department::factory()->create(['name' => 'IT Support']);
    $student = User::factory()->create([
        'role' => UserRole::STUDENT,
        'name' => 'Sam Student',
        'student_id' => 'STU-2048',
    ]);
    $request = requestViewRecord($department, $student);
    $request->forceFill(['location' => 'Building 4, Room 210'])->save();

    renderRequestView($request, requestViewHead($department))
        ->assertSee('Broken classroom projector')
        ->assertSee('Projector does not start.')
        ->assertSee('Please inspect it.')
        ->assertSee('Building 4, Room 210')
        ->assertSee('Sam Student')
        ->assertSee('STU-2048');
});

test('student-entered description is escaped and keeps line breaks', function () {
    app()->setLocale('en');
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = requestViewRecord($department, $student, [
        'description' => "<script>alert(1)</script>\n<b>x</b>",
    ]);

    $html = renderRequestView($request, requestViewHead($department))->html();

    expect($html)
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->toContain('&lt;b&gt;x&lt;/b&gt;')
        ->toContain('whitespace-pre-line')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<b>x</b>');
});

test('a head from another department cannot open the request view', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = requestViewRecord($department, $student);
    $head = requestViewHead($otherDepartment);

    Filament::setCurrentPanel('admin');
    $this->actingAs($head)
        ->get(RequestResource::getUrl('view', ['record' => $request]))
        ->assertNotFound();
});

test('linked AI result is labeled as a suggestion and omits confidence', function () {
    app()->setLocale('en');
    $department = Department::factory()->create(['name' => 'IT Support']);
    $suggestedDepartment = Department::factory()->create(['name' => 'Student Affairs']);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $category = Category::create([
        'department_id' => $suggestedDepartment->id,
        'key' => 'network_access',
        'name_en' => 'Network access',
        'name_ar' => 'الوصول إلى الشبكة',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $analysis = AiResult::factory()->create([
        'student_id' => $student->id,
        'suggested_type' => RequestType::SERVICE_REQUEST->value,
        'suggested_priority' => 'high',
        'suggested_category_id' => $category->id,
        'suggested_department_id' => $suggestedDepartment->id,
        'summary' => 'The student likely needs network access.',
        'confidence' => '0.9876',
    ]);
    $request = requestViewRecord($department, $student, ['ai_result_id' => $analysis->id]);

    renderRequestView($request, requestViewHead($department))
        ->assertSee(__('requests.view_sections.ai_suggestion'))
        ->assertSee(__('requests.ai.suggestion_warning'))
        ->assertSee(__('requests.type.service_request'))
        ->assertSee(__('requests.priority.high'))
        ->assertSee('Network access')
        ->assertSee('Student Affairs')
        ->assertSee('The student likely needs network access.')
        ->assertDontSee('0.9876');
});

test('AI suggestion section displays its localized empty message when no result is linked', function () {
    app()->setLocale('en');
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = requestViewRecord($department, $student);

    renderRequestView($request, requestViewHead($department))
        ->assertSee(__('requests.ai.empty'));
});

test('request history presents department names, status labels, reasons, and a safe unknown fallback', function () {
    app()->setLocale('en');
    $source = Department::factory()->create(['name' => 'IT Support']);
    $target = Department::factory()->create(['name' => 'Maintenance & Facilities']);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = requestViewRecord($target, $student);
    RequestEvent::create([
        'request_id' => $request->id,
        'event_type' => 'redirected',
        'from_value' => (string) $source->id,
        'to_value' => (string) $target->id,
        'reason' => 'Electrical inspection required',
    ]);
    RequestEvent::create([
        'request_id' => $request->id,
        'event_type' => 'status_changed',
        'from_value' => 'new',
        'to_value' => 'in_progress',
    ]);
    RequestEvent::create([
        'request_id' => $request->id,
        'event_type' => 'legacy_event',
        'from_value' => 'old-value',
        'to_value' => 'new-value',
    ]);

    renderRequestView($request, requestViewHead($target))
        ->assertSee('From IT Support to Maintenance & Facilities')
        ->assertSee('Electrical inspection required')
        ->assertSee(__('requests.status.new'))
        ->assertSee(__('requests.status.in_progress'))
        ->assertSee(__('requests.events.types.unknown'))
        ->assertDontSee('from 1 to 2');
});

test('history department-name query count stays constant as events grow', function () {
    $source = Department::factory()->create(['name' => 'IT Support']);
    $target = Department::factory()->create(['name' => 'Maintenance & Facilities']);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = requestViewHead($target);
    $request = requestViewRecord($target, $student);

    RequestEvent::create([
        'request_id' => $request->id,
        'event_type' => 'redirected',
        'from_value' => (string) $source->id,
        'to_value' => (string) $target->id,
        'reason' => 'First redirect',
    ]);

    $departmentQueriesFor = function (int $eventCount) use ($request, $head, $source, $target): int {
        while ($request->requestEvents()->count() < $eventCount) {
            RequestEvent::create([
                'request_id' => $request->id,
                'event_type' => 'redirected',
                'from_value' => (string) $source->id,
                'to_value' => (string) $target->id,
                'reason' => 'Additional redirect',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        renderRequestView($request, $head);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return collect($queries)
            ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'departments'))
            ->count();
    };

    expect($departmentQueriesFor(1))->toBe($departmentQueriesFor(8));
});
