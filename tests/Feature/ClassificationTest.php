<?php

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\Requests\Pages\ListRequests;
use App\Filament\Admin\Resources\Requests\Pages\ViewRequest;
use App\Filament\Admin\Resources\Requests\RequestResource;
use App\Models\Category;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\RequestEventPresenter;
use App\Services\UpdateClassification;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses()->group('safety-net');

function classificationHead(Department $department): User
{
    return User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
}

function classificationCategory(Department $department, array $attributes = []): Category
{
    return Category::create(array_merge([
        'department_id' => $department->id,
        'key' => 'classification_category',
        'name_en' => 'Network access',
        'name_ar' => 'الوصول إلى الشبكة',
        'is_active' => true,
        'sort_order' => 1,
    ], $attributes));
}

function classificationRequest(Department $department, User $student, RequestStatus $status = RequestStatus::NEW, array $attributes = []): ServiceRequest
{
    return ServiceRequest::factory()->create(array_merge([
        'student_id' => $student->id,
        'current_department_id' => $department->id,
        'status' => $status,
        'type' => RequestType::ISSUE,
        'priority' => RequestPriority::LOW,
    ], $attributes));
}

test('a head can classify own-department requests in new and in-progress', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $category = classificationCategory($department);

    foreach ([RequestStatus::NEW, RequestStatus::IN_PROGRESS] as $status) {
        $request = classificationRequest($department, $student, $status);

        $updated = app(UpdateClassification::class)->handle(
            $request,
            RequestType::INQUIRY,
            $category->id,
            RequestPriority::HIGH,
            $head,
        );

        expect($updated->type)->toBe(RequestType::INQUIRY)
            ->and($updated->category_id)->toBe($category->id)
            ->and($updated->priority)->toBe(RequestPriority::HIGH);
    }
});

test('resolved and closed requests deny classification in the service policy and table action', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $category = classificationCategory($department);
    $requests = collect([RequestStatus::RESOLVED, RequestStatus::CLOSED])
        ->map(fn (RequestStatus $status): ServiceRequest => classificationRequest($department, $student, $status));

    foreach ($requests as $request) {
        expect(fn () => app(UpdateClassification::class)->handle(
            $request,
            RequestType::INQUIRY,
            $category->id,
            RequestPriority::HIGH,
            $head,
        ))->toThrow(DomainException::class)
            ->and(Gate::forUser($head)->allows('classify', $request))->toBeFalse();
    }

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);
    $list = Livewire::test(ListRequests::class);

    foreach ($requests as $request) {
        $list->assertTableActionHidden('editClassification', $request);
    }
});

test('the classification table action uses the service and sends a success notification', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $category = classificationCategory($department);
    $request = classificationRequest($department, $student);

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);

    Livewire::test(ListRequests::class)
        ->assertTableActionVisible('editClassification', $request)
        ->callTableAction('editClassification', $request, [
            'type' => RequestType::INQUIRY->value,
            'category_id' => $category->id,
            'priority' => RequestPriority::HIGH->value,
        ])
        ->assertNotified(__('requests.notifications.classification_updated'));

    expect($request->fresh()->type)->toBe(RequestType::INQUIRY)
        ->and($request->fresh()->category_id)->toBe($category->id)
        ->and($request->fresh()->priority)->toBe(RequestPriority::HIGH)
        ->and(RequestEvent::query()->where('event_type', 'classification_changed')->count())->toBe(1);
});

test('another department head cannot classify or open the request', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $request = classificationRequest($department, $student);
    $head = classificationHead($otherDepartment);

    expect(Gate::forUser($head)->allows('classify', $request))->toBeFalse();
    expect(fn () => app(UpdateClassification::class)->handle(
        $request,
        RequestType::INQUIRY,
        null,
        RequestPriority::HIGH,
        $head,
    ))->toThrow(AuthorizationException::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs($head)
        ->get(RequestResource::getUrl('view', ['record' => $request]))
        ->assertNotFound();
});

test('foreign inactive and forged category ids are rejected by the classification service', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $request = classificationRequest($department, $student);
    $foreignCategory = classificationCategory($otherDepartment);
    $inactiveCategory = classificationCategory($department, [
        'key' => 'inactive_category',
        'is_active' => false,
    ]);
    $forgedId = (int) Category::query()->max('id') + 1000;

    foreach ([$foreignCategory->id, $inactiveCategory->id, $forgedId] as $categoryId) {
        expect(fn () => app(UpdateClassification::class)->handle(
            $request,
            RequestType::INQUIRY,
            $categoryId,
            RequestPriority::HIGH,
            $head,
        ))->toThrow(DomainException::class);
    }
});

test('classification writes one internal event with old and new values only for changed fields', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $oldCategory = classificationCategory($department);
    $newCategory = classificationCategory($department, [
        'key' => 'facilities',
        'name_en' => 'Facilities',
        'name_ar' => 'المرافق',
        'sort_order' => 2,
    ]);
    $request = classificationRequest($department, $student, attributes: [
        'type' => RequestType::ISSUE,
        'category_id' => $oldCategory->id,
        'priority' => RequestPriority::LOW,
    ]);

    app(UpdateClassification::class)->handle(
        $request,
        RequestType::INQUIRY,
        $newCategory->id,
        RequestPriority::HIGH,
        $head,
    );

    $event = RequestEvent::query()->sole();

    expect($event->event_type)->toBe('classification_changed')
        ->and($event->is_internal)->toBeTrue()
        ->and($event->actor_id)->toBe($head->id)
        ->and($event->metadata)->toEqual([
            'changes' => [
                'type' => ['old' => RequestType::ISSUE->value, 'new' => RequestType::INQUIRY->value],
                'category_id' => ['old' => $oldCategory->id, 'new' => $newCategory->id],
                'priority' => ['old' => RequestPriority::LOW->value, 'new' => RequestPriority::HIGH->value],
            ],
        ]);
});

test('classification event details show translated field values and localized category names', function () {
    app()->setLocale('en');
    $presenter = new RequestEventPresenter([], [42 => 'Facilities']);
    $event = new RequestEvent([
        'event_type' => 'classification_changed',
        'metadata' => [
            'changes' => [
                'type' => ['old' => RequestType::ISSUE->value, 'new' => RequestType::INQUIRY->value],
                'category_id' => ['old' => null, 'new' => 42],
                'priority' => ['old' => RequestPriority::LOW->value, 'new' => RequestPriority::HIGH->value],
            ],
        ],
    ]);

    expect($presenter->present($event)['description'])
        ->toBe('Type changed from Issue to Inquiry; Category changed from Unclassified to Facilities; Priority changed from Low to High');
});

test('the request history renders classification changes through the event presenter', function () {
    app()->setLocale('en');
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $oldCategory = classificationCategory($department);
    $newCategory = classificationCategory($department, [
        'key' => 'facilities',
        'name_en' => 'Facilities',
        'name_ar' => 'المرافق',
        'sort_order' => 2,
    ]);
    $request = classificationRequest($department, $student, attributes: [
        'category_id' => $oldCategory->id,
    ]);

    app(UpdateClassification::class)->handle(
        $request,
        RequestType::INQUIRY,
        $newCategory->id,
        RequestPriority::HIGH,
        $head,
    );

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);

    Livewire::test(ViewRequest::class, ['record' => $request->getRouteKey()])
        ->assertSee('Type changed from Issue to Inquiry')
        ->assertSee('Category changed from Network access to Facilities')
        ->assertSee('Priority changed from Low to High');
});

test('classification with no changed fields does not write an event', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $category = classificationCategory($department);
    $request = classificationRequest($department, $student, attributes: [
        'category_id' => $category->id,
    ]);

    app(UpdateClassification::class)->handle(
        $request,
        RequestType::ISSUE,
        $category->id,
        RequestPriority::LOW,
        $head,
    );

    $this->assertDatabaseCount('request_events', 0);
});

test('a null type can be classified but a non-null type cannot be cleared', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $request = classificationRequest($department, $student, attributes: ['type' => null]);

    app(UpdateClassification::class)->handle(
        $request,
        RequestType::SERVICE_REQUEST,
        $request->category_id,
        RequestPriority::HIGH,
        $head,
    );

    expect($request->fresh()->type)->toBe(RequestType::SERVICE_REQUEST);
    expect(fn () => app(UpdateClassification::class)->handle(
        $request->fresh(),
        null,
        $request->category_id,
        RequestPriority::HIGH,
        $head,
    ))->toThrow(DomainException::class);
});

test('classification rolls back request changes when audit event creation fails', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $category = classificationCategory($department);
    $request = classificationRequest($department, $student);
    $original = $request->only(['type', 'category_id', 'priority']);
    $modelEvent = 'eloquent.creating: '.RequestEvent::class;
    Event::listen($modelEvent, static function (): never {
        throw new RuntimeException('Simulated request-event creation failure.');
    });

    try {
        expect(fn () => app(UpdateClassification::class)->handle(
            $request,
            RequestType::INQUIRY,
            $category->id,
            RequestPriority::HIGH,
            $head,
        ))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($modelEvent);
    }

    expect(ServiceRequest::query()->findOrFail($request->id)->only(['type', 'category_id', 'priority']))
        ->toEqual($original);
    $this->assertDatabaseCount('request_events', 0);
});

test('classification columns filters and priority sorting work', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = classificationHead($department);
    $category = classificationCategory($department);
    $classified = classificationRequest($department, $student, attributes: [
        'type' => RequestType::ISSUE,
        'category_id' => $category->id,
        'priority' => RequestPriority::HIGH,
    ]);
    $unclassified = classificationRequest($department, $student, attributes: [
        'type' => null,
        'category_id' => null,
        'priority' => RequestPriority::LOW,
    ]);
    $unclassified->forceFill(['category_id' => null])->save();
    $otherDepartmentRequest = classificationRequest($otherDepartment, $student);

    Filament::setCurrentPanel('admin');
    $this->actingAs($head);
    $list = Livewire::test(ListRequests::class);

    $list->assertTableColumnExists('type', record: $unclassified)
        ->assertTableColumnExists('category.name', record: $classified)
        ->assertTableColumnExists('priority', record: $classified)
        ->assertTableFilterExists('type')
        ->assertTableFilterExists('category_id')
        ->assertTableFilterExists('priority')
        ->assertTableFilterExists('unclassified_only');

    $list->filterTable('type', RequestType::ISSUE->value);
    expect($list->instance()->getFilteredTableQuery()->pluck('id')->all())->toBe([$classified->id]);

    $list->resetTableFilters()->filterTable('category_id', $category->id);
    expect($list->instance()->getFilteredTableQuery()->pluck('id')->all())->toBe([$classified->id]);

    $list->resetTableFilters()->filterTable('priority', RequestPriority::HIGH->value);
    expect($list->instance()->getFilteredTableQuery()->pluck('id')->all())->toBe([$classified->id]);

    $list->resetTableFilters()->filterTable('unclassified_only');
    expect($list->instance()->getFilteredTableQuery()->pluck('id')->all())->toBe([$unclassified->id]);

    expect($list->instance()->getTable()->getColumn('priority')->isSortable())->toBeTrue();
});
