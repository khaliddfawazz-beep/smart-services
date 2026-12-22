<?php

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Department;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses()->group('schema-contract');

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('The schema-contract group requires MySQL.');
    }
});

function contractColumn(string $table, string $column): ?array
{
    foreach (Schema::getColumns($table) as $definition) {
        if ($definition['name'] === $column) {
            return $definition;
        }
    }

    return null;
}

function contractIndexExists(string $table, array $columns, bool $unique = false): bool
{
    foreach (Schema::getIndexes($table) as $index) {
        if ($index['columns'] === $columns && $index['unique'] === $unique) {
            return true;
        }
    }

    return false;
}

function contractForeignKey(string $table, string $column): ?array
{
    foreach (Schema::getForeignKeys($table) as $foreignKey) {
        if ($foreignKey['columns'] === [$column]) {
            return $foreignKey;
        }
    }

    return null;
}

function contractCategory(Department $department): Category
{
    $values = [
        'department_id' => $department->id,
        'key' => 'active-'.uniqid(),
        'name' => 'Active category',
        'name_ar' => 'فئة نشطة',
        'name_en' => 'Active category',
        'is_active' => true,
        'sort_order' => 1,
    ];
    $columns = array_column(Schema::getColumns('categories'), 'name');

    return Category::query()->forceCreate(array_intersect_key($values, array_flip($columns)));
}

function contractRequestValues(User $student, ?Department $department): array
{
    $values = [
        'user_id' => $student->id,
        'student_id' => $student->id,
        'title' => 'Schema contract request',
        'description' => 'Schema contract request description',
        'type' => 'issue',
        'priority' => 'medium',
        'status' => 'new',
        'current_department_id' => $department?->id,
        'category_id' => null,
        'department_assigned_at' => now(),
        'redirect_count' => 0,
        'ai_result_id' => null,
        'idempotency_key' => uniqid('request-', true),
        'routing_source' => null,
    ];
    $columns = array_column(Schema::getColumns('requests'), 'name');

    return array_intersect_key($values, array_flip($columns));
}

function contractCreateRequest(User $student, Department $department): ServiceRequest
{
    $values = contractRequestValues($student, $department);

    if (in_array('category_id', array_column(Schema::getColumns('requests'), 'name'), true)) {
        $values['category_id'] = contractCategory($department)->id;
    }

    return ServiceRequest::query()->forceCreate($values);
}

test('departments have a slug column', function () {
    expect(contractColumn('departments', 'slug'))->not->toBeNull();
});

test('department slugs have a unique index', function () {
    expect(contractIndexExists('departments', ['slug'], true))->toBeTrue();
});

test('departments have a nullable description column', function () {
    expect(contractColumn('departments', 'description'))->toMatchArray(['nullable' => true]);
});

test('users department foreign key restricts department deletion', function () {
    expect(contractForeignKey('users', 'department_id')['on_delete'])->toBe('restrict');
});

test('a department with users cannot be deleted', function () {
    $department = Department::create(['name' => 'Department with users']);
    User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
    ]);

    expect(fn () => $department->delete())->toThrow(QueryException::class);
});

test('category department_id is not nullable', function () {
    expect(contractColumn('categories', 'department_id'))->toMatchArray(['nullable' => false]);
});

test('category department foreign key restricts department deletion', function () {
    expect(contractForeignKey('categories', 'department_id'))->toMatchArray(['on_delete' => 'restrict']);
});

test('categories have a unique department and key index', function () {
    expect(contractIndexExists('categories', ['department_id', 'key'], true))->toBeTrue();
});

test('categories have a key column', function () {
    expect(contractColumn('categories', 'key'))->not->toBeNull();
});

test('categories have a name_ar column', function () {
    expect(contractColumn('categories', 'name_ar'))->not->toBeNull();
});

test('categories have a name_en column', function () {
    expect(contractColumn('categories', 'name_en'))->not->toBeNull();
});

test('categories have an is_active column', function () {
    expect(contractColumn('categories', 'is_active'))->not->toBeNull();
});

test('categories have a sort_order column', function () {
    expect(contractColumn('categories', 'sort_order'))->not->toBeNull();
});

test('requests use student_id', function () {
    expect(contractColumn('requests', 'student_id'))->not->toBeNull();
});

test('requests do not have user_id', function () {
    expect(contractColumn('requests', 'user_id'))->toBeNull();
});

test('request current_department_id is not nullable', function () {
    expect(contractColumn('requests', 'current_department_id'))->toMatchArray(['nullable' => false]);
});

test('request current department foreign key restricts department deletion', function () {
    expect(contractForeignKey('requests', 'current_department_id'))->toMatchArray(['on_delete' => 'restrict']);
});

test('request student foreign key restricts student deletion', function () {
    expect(contractForeignKey('requests', 'student_id'))->toMatchArray(['on_delete' => 'restrict']);
});

test('requests have a category_id column', function () {
    expect(contractColumn('requests', 'category_id'))->not->toBeNull();
});

test('requests have an ai_result_id column', function () {
    expect(contractColumn('requests', 'ai_result_id'))->not->toBeNull();
});

test('requests have an idempotency_key column', function () {
    expect(contractColumn('requests', 'idempotency_key'))->not->toBeNull();
});

test('requests have a resolved_at column', function () {
    expect(contractColumn('requests', 'resolved_at'))->not->toBeNull();
});

test('requests have a closed_at column', function () {
    expect(contractColumn('requests', 'closed_at'))->not->toBeNull();
});

test('requests do not have a category string column', function () {
    expect(contractColumn('requests', 'category'))->toBeNull();
});

test('requests do not have an ai_confidence column', function () {
    expect(contractColumn('requests', 'ai_confidence'))->toBeNull();
});

test('request type is nullable', function () {
    expect(contractColumn('requests', 'type'))->toMatchArray(['nullable' => true]);
});

test('request type is not a MySQL enum', function () {
    expect(contractColumn('requests', 'type')['type_name'])->not->toBe('enum');
});

test('request status is not a MySQL enum', function () {
    expect(contractColumn('requests', 'status')['type_name'])->not->toBe('enum');
});

test('request priority is not a MySQL enum', function () {
    expect(contractColumn('requests', 'priority')['type_name'])->not->toBe('enum');
});

test('request routing_source is not a MySQL enum', function () {
    expect(contractColumn('requests', 'routing_source')['type_name'])->not->toBe('enum');
});

test('requests have a unique student and idempotency key index', function () {
    expect(contractIndexExists('requests', ['student_id', 'idempotency_key'], true))->toBeTrue();
});

test('requests have a department status created index', function () {
    expect(contractIndexExists('requests', ['current_department_id', 'status', 'created_at']))->toBeTrue();
});

test('requests have a student created index', function () {
    expect(contractIndexExists('requests', ['student_id', 'created_at']))->toBeTrue();
});

test('a request cannot be inserted without a department', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $values = contractRequestValues($student, null);

    if (in_array('category_id', array_column(Schema::getColumns('requests'), 'name'), true)) {
        $values['category_id'] = contractCategory(Department::create(['name' => 'Request category department']))->id;
    }

    expect(fn () => DB::table('requests')->insert($values))->toThrow(QueryException::class);
});

test('a department with requests cannot be deleted', function () {
    $department = Department::create(['name' => 'Department with requests']);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    contractCreateRequest($student, $department);

    expect(fn () => $department->delete())->toThrow(QueryException::class);
});

test('a student with requests cannot be deleted', function () {
    $department = Department::create(['name' => 'Request department']);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    contractCreateRequest($student, $department);

    expect(fn () => $student->delete())->toThrow(QueryException::class);
});

test('the request status enum does not include redirected', function () {
    expect(RequestStatus::tryFrom('redirected'))->toBeNull();
});

test('the request status enum does not include routed', function () {
    expect(RequestStatus::tryFrom('routed'))->toBeNull();
});

test('redirecting a request sets its status to new', function () {
    $source = Department::create(['name' => 'Redirect source']);
    $target = Department::create(['name' => 'Redirect target']);
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $source->id,
    ]);
    $request = contractCreateRequest($student, $source);

    app(\App\Services\RedirectRequest::class)->handle($request, $target->id, 'Redirect reason', $head);

    expect($request->fresh()->status)->toBe(RequestStatus::NEW);
});

test('request events have a nullable JSON metadata column', function () {
    $metadata = contractColumn('request_events', 'metadata');

    expect($metadata)->toMatchArray(['type_name' => 'json', 'nullable' => true]);
});

test('request events have a request and created index', function () {
    expect(contractIndexExists('request_events', ['request_id', 'created_at']))->toBeTrue();
});

test('request event_type has a maximum length of 50', function () {
    $type = contractColumn('request_events', 'event_type')['type'];
    $length = preg_match('/^varchar\((\d+)\)$/', $type, $matches) === 1
        ? (int) $matches[1]
        : null;

    expect($length !== null && $length <= 50)->toBeTrue();
});

test('AI results have a student_id column', function () {
    expect(contractColumn('ai_results', 'student_id'))->not->toBeNull();
});

test('AI results record analysis mode and safety decisions', function () {
    expect(contractColumn('ai_results', 'safety_risk'))->toMatchArray([
        'nullable' => false,
        'default' => '0',
    ])
        ->and(contractColumn('ai_results', 'needs_manual_department'))->toMatchArray([
            'nullable' => false,
            'default' => '0',
        ])
        ->and(contractColumn('ai_results', 'mode'))->toMatchArray([
            'nullable' => true,
        ]);
});

test('AI result student foreign key restricts student deletion', function () {
    expect(contractForeignKey('ai_results', 'student_id'))->toMatchArray(['on_delete' => 'restrict']);
});

test('AI results do not have a foreign key to requests', function () {
    expect(collect(Schema::getForeignKeys('ai_results'))
        ->contains(fn (array $foreignKey): bool => $foreignKey['foreign_table'] === 'requests'))->toBeFalse();
});

test('AI result raw_response is nullable', function () {
    expect(contractColumn('ai_results', 'raw_response'))->toMatchArray(['nullable' => true]);
});

test('AI results have a model column', function () {
    expect(contractColumn('ai_results', 'model'))->not->toBeNull();
});

test('AI results have a prompt_version column', function () {
    expect(contractColumn('ai_results', 'prompt_version'))->not->toBeNull();
});

test('AI results have a status column', function () {
    expect(contractColumn('ai_results', 'status'))->not->toBeNull();
});

test('AI results have a latency_ms column', function () {
    expect(contractColumn('ai_results', 'latency_ms'))->not->toBeNull();
});

test('AI results have a suggested_type column', function () {
    expect(contractColumn('ai_results', 'suggested_type'))->not->toBeNull();
});

test('AI results have a suggested_priority column', function () {
    expect(contractColumn('ai_results', 'suggested_priority'))->not->toBeNull();
});

test('AI results have a suggested_category_id column', function () {
    expect(contractColumn('ai_results', 'suggested_category_id'))->not->toBeNull();
});

test('AI results have a suggested_department_id column', function () {
    expect(contractColumn('ai_results', 'suggested_department_id'))->not->toBeNull();
});

test('AI results have an outcome column', function () {
    expect(contractColumn('ai_results', 'outcome'))->not->toBeNull();
});

test('knowledge article creator foreign key sets null on user deletion', function () {
    expect(contractForeignKey('knowledge_articles', 'created_by'))->toMatchArray(['on_delete' => 'set null']);
});

test('knowledge article updater foreign key sets null on user deletion', function () {
    expect(contractForeignKey('knowledge_articles', 'updated_by'))->toMatchArray(['on_delete' => 'set null']);
});

test('knowledge article category foreign key preserves the category reference on delete', function () {
    $foreignKey = contractForeignKey('knowledge_articles', 'category_id');

    expect($foreignKey)->not->toBeNull()
        ->and($foreignKey['on_delete'])->toBeIn(['restrict', 'no action']);
});

test('pending uploads have the documented columns and nullable claim timestamp', function () {
    expect(contractColumn('pending_uploads', 'id'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'student_id'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'path'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'mime'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'size'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'expires_at'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'claimed_at'))->toMatchArray(['nullable' => true])
        ->and(contractColumn('pending_uploads', 'created_at'))->not->toBeNull()
        ->and(contractColumn('pending_uploads', 'updated_at'))->not->toBeNull();
});

test('knowledge sync documents have the required fields, unique department, and restricted foreign key', function () {
    expect(contractColumn('knowledge_sync_documents', 'id'))->not->toBeNull()
        ->and(contractColumn('knowledge_sync_documents', 'department_id'))->not->toBeNull()
        ->and(contractColumn('knowledge_sync_documents', 'dify_document_id'))->toMatchArray(['nullable' => true])
        ->and(contractColumn('knowledge_sync_documents', 'last_hash'))->toMatchArray(['nullable' => true])
        ->and(contractColumn('knowledge_sync_documents', 'last_batch_id'))->toMatchArray(['nullable' => true])
        ->and(contractColumn('knowledge_sync_documents', 'status'))->not->toBeNull()
        ->and(contractColumn('knowledge_sync_documents', 'last_error'))->toMatchArray(['nullable' => true])
        ->and(contractColumn('knowledge_sync_documents', 'last_synced_at'))->toMatchArray(['nullable' => true])
        ->and(contractColumn('knowledge_sync_documents', 'created_at'))->not->toBeNull()
        ->and(contractColumn('knowledge_sync_documents', 'updated_at'))->not->toBeNull()
        ->and(contractIndexExists('knowledge_sync_documents', ['department_id'], true))->toBeTrue()
        ->and(contractForeignKey('knowledge_sync_documents', 'department_id'))
        ->toMatchArray(['foreign_table' => 'departments', 'on_delete' => 'restrict']);
});

test('pending upload IDs are UUID primary keys', function () {
    $id = contractColumn('pending_uploads', 'id');

    expect($id['type'])->toMatch('/^(char|varchar)\(36\)$/')
        ->and(contractIndexExists('pending_uploads', ['id'], true))->toBeTrue();
});

test('pending upload student foreign key restricts student deletion', function () {
    expect(contractForeignKey('pending_uploads', 'student_id'))->toMatchArray(['on_delete' => 'restrict']);
});

test('pending upload paths have a unique index', function () {
    expect(contractIndexExists('pending_uploads', ['path'], true))->toBeTrue();
});
