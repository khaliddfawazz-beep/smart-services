<?php

use App\Enums\UserRole;
use App\Models\AiResult;
use App\Models\Department;
use App\Models\User;

function createAnsweredAnalysis(User $student, array $overrides = []): AiResult
{
    return AiResult::factory()->create([
        'student_id' => $student->id,
        'rag_status' => 'answered',
        ...$overrides,
    ]);
}

test('a student can mark their answered analysis solved and repeat the request', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $analysis = createAnsweredAnalysis($student);
    $headers = ['Accept' => 'application/json'];

    $this->actingAs($student)
        ->post("/api/analyses/{$analysis->id}/solved", [], $headers)
        ->assertNoContent()
        ->assertContent('');

    expect($analysis->fresh()->outcome)->toBe('solved');

    $this->post("/api/analyses/{$analysis->id}/solved", [], $headers)
        ->assertNoContent()
        ->assertContent('');

    expect($analysis->fresh()->outcome)->toBe('solved');
});

test('only the owning student can mark an analysis solved', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $otherStudent = User::factory()->create(['role' => UserRole::STUDENT]);
    $analysis = createAnsweredAnalysis($otherStudent);

    $this->actingAs($student)
        ->post("/api/analyses/{$analysis->id}/solved", [], ['Accept' => 'application/json'])
        ->assertNotFound()
        ->assertJsonPath('code', 'not_found');

    expect($analysis->fresh()->outcome)->toBeNull();
});

test('guests and department heads cannot mark an analysis solved', function () {
    $department = Department::factory()->create();
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
    $analysis = createAnsweredAnalysis($student);
    $url = "/api/analyses/{$analysis->id}/solved";

    $this->post($url, [], ['Accept' => 'application/json'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');

    $this->actingAs($head)
        ->post($url, [], ['Accept' => 'application/json'])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    expect($analysis->fresh()->outcome)->toBeNull();
});

test('only answered analyses can be marked solved and submitted analyses conflict', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $headers = ['Accept' => 'application/json'];
    $notAnswered = createAnsweredAnalysis($student, ['rag_status' => 'no_answer']);
    $submitted = createAnsweredAnalysis($student, ['outcome' => 'submitted']);

    $this->actingAs($student)
        ->post("/api/analyses/{$notAnswered->id}/solved", [], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'analysis_not_answered');

    $this->post("/api/analyses/{$submitted->id}/solved", [], $headers)
        ->assertConflict()
        ->assertJsonPath('code', 'analysis_already_submitted');

    expect($notAnswered->fresh()->outcome)->toBeNull()
        ->and($submitted->fresh()->outcome)->toBe('submitted');
});

test('marking analyses solved is limited to twenty requests per minute per student', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $analysis = createAnsweredAnalysis($student);
    $this->actingAs($student);
    $url = "/api/analyses/{$analysis->id}/solved";

    foreach (range(1, 20) as $_) {
        $this->post($url, [], ['Accept' => 'application/json'])->assertNoContent();
    }

    $this->post($url, [], ['Accept' => 'application/json'])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests');
});
