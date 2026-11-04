<?php

use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\QueryException;

uses()->group('safety-net');

function createRequestForAiResult(User $student, Department $department, ?int $aiResultId = null): ServiceRequest
{
    return ServiceRequest::query()->forceCreate([
        'student_id' => $student->id,
        'title' => 'AI-linked request',
        'description' => 'Request description',
        'type' => 'issue',
        'priority' => 'medium',
        'status' => 'new',
        'current_department_id' => $department->id,
        'ai_result_id' => $aiResultId,
    ]);
}

test('a failed analysis can be stored without a raw response or ticket', function () {
    $analysis = AiResult::factory()->failed()->create();

    expect($analysis->raw_response)->toBeNull()
        ->and($analysis->status)->toBe('failed')
        ->and($analysis->ticket)->toBeNull();
});

test('a solved analysis can exist without a ticket', function () {
    $analysis = AiResult::factory()->success()->create(['outcome' => 'solved']);

    expect($analysis->outcome)->toBe('solved')
        ->and($analysis->ticket)->toBeNull();
});

test('a ticket resolves its analysis through ai_result_id', function () {
    $student = User::factory()->create();
    $department = Department::create(['name' => 'IT Support']);
    $analysis = AiResult::factory()->create(['student_id' => $student->id]);
    $request = createRequestForAiResult($student, $department, $analysis->id);

    expect($request->fresh()->aiResult->is($analysis))->toBeTrue()
        ->and($analysis->fresh()->ticket->is($request))->toBeTrue()
        ->and($analysis->fresh()->serviceRequest->is($request))->toBeTrue();
});

test('an analysis cannot be linked to two tickets', function () {
    $student = User::factory()->create();
    $department = Department::create(['name' => 'IT Support']);
    $analysis = AiResult::factory()->create(['student_id' => $student->id]);

    createRequestForAiResult($student, $department, $analysis->id);

    expect(fn () => createRequestForAiResult($student, $department, $analysis->id))
        ->toThrow(QueryException::class);
});

test('a student with analyses cannot be deleted', function () {
    $student = User::factory()->create();
    AiResult::factory()->create(['student_id' => $student->id]);

    expect(fn () => $student->delete())->toThrow(QueryException::class);
});

test('request event metadata is cast to an array and the event remains immutable', function () {
    $student = User::factory()->create();
    $department = Department::create(['name' => 'IT Support']);
    $request = createRequestForAiResult($student, $department);
    $event = RequestEvent::create([
        'request_id' => $request->id,
        'event_type' => 'note',
        'actor_id' => $student->id,
        'metadata' => ['source' => 'test'],
    ]);

    expect($event->metadata)->toBe(['source' => 'test'])
        ->and(fn () => $event->update(['metadata' => ['source' => 'changed']]))
        ->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);
});

test('deleting a knowledge article creator keeps the article and nulls its creator', function () {
    $creator = User::factory()->create();
    $department = Department::create(['name' => 'IT Support']);
    $category = Category::create([
        'department_id' => $department->id,
        'key' => 'accounts',
        'name_ar' => 'الحسابات',
        'name_en' => 'Accounts',
    ]);
    $article = KnowledgeArticle::forceCreate([
        'department_id' => $department->id,
        'category_id' => $category->id,
        'title' => 'Account guide',
        'content' => 'Article content',
        'created_by' => $creator->id,
        'updated_by' => $creator->id,
    ]);

    $creator->delete();

    expect(KnowledgeArticle::query()->find($article->id))->not->toBeNull()
        ->and($article->fresh()->created_by)->toBeNull()
        ->and($article->fresh()->updated_by)->toBeNull();
});
