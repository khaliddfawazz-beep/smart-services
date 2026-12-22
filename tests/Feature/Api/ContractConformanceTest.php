<?php

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\UserRole;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\RetrievalResult;
use App\Services\Dify\RetrievedPassage;
use App\Services\Dify\WorkflowResult;
use Database\Factories\KnowledgeArticleFactory;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\Support\FakeDifyGateway;

/**
 * @see https://laravel.com/docs/12.x/http-tests
 * @see https://laravel.com/docs/12.x/seeding
 */
function conformanceExamples(): array
{
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document, 'Could not read docs/api-contract.md.');

    preg_match_all(
        '/<!-- example: ([a-z0-9-]+) -->\s*```json\s*(.*?)\s*```/s',
        $document,
        $matches,
        PREG_SET_ORDER,
    );

    $examples = [];

    foreach ($matches as $match) {
        Assert::assertArrayNotHasKey($match[1], $examples, "Duplicate JSON example marker [{$match[1]}].");
        $examples[$match[1]] = json_decode($match[2], true, flags: JSON_THROW_ON_ERROR);
    }

    Assert::assertSame(
        substr_count($document, '```json'),
        count($examples),
        'Every JSON example in docs/api-contract.md must have one stable marker.',
    );

    return $examples;
}

/**
 * @param  array<string, string>  $nullableTypes
 */
function conformanceAssertShape(
    mixed $expected,
    mixed $actual,
    string $endpoint,
    string $path = '',
    array $nullableTypes = [],
): void {
    $field = $path === '' ? 'response' : $path;

    if ($expected === null || $actual === null) {
        if (isset($nullableTypes[$path])) {
            $type = $nullableTypes[$path];
            Assert::assertTrue(
                $actual === null || conformanceHasType($actual, $type),
                "{$endpoint} field [{$field}] must be null or {$type}.",
            );

            if ($actual !== null && $expected === null && $type === 'object') {
                $schema = match ($path) {
                    'request.suggested_department' => [
                        'id' => 1,
                        'slug' => 'it_support',
                        'name' => ['ar' => 'Arabic name', 'en' => 'English name'],
                    ],
                    'request.category' => [
                        'key' => 'network',
                        'name' => ['ar' => 'Arabic name', 'en' => 'English name'],
                    ],
                    'request.attachment' => ['mime' => 'image/jpeg', 'size' => 1],
                    default => [],
                };
                conformanceAssertShape($schema, $actual, $endpoint, $path, $nullableTypes);
            }

            return;
        }

        Assert::assertSame(
            $expected,
            $actual,
            "{$endpoint} field [{$field}] has an unexpected null value.",
        );

        return;
    }

    if (isset($nullableTypes[$path])) {
        Assert::assertTrue(
            conformanceHasType($actual, $nullableTypes[$path]),
            "{$endpoint} field [{$field}] must be null or {$nullableTypes[$path]}.",
        );
    }

    if (is_array($expected)) {
        Assert::assertIsArray($actual, "{$endpoint} field [{$field}] must be an array or object.");

        if (array_is_list($expected)) {
            Assert::assertTrue(array_is_list($actual), "{$endpoint} field [{$field}] must be an array.");
            Assert::assertGreaterThanOrEqual(
                count($expected),
                count($actual),
                "{$endpoint} field [{$field}] must contain at least the documented element shape.",
            );

            foreach ($expected as $index => $expectedValue) {
                conformanceAssertShape(
                    $expectedValue,
                    $actual[$index],
                    $endpoint,
                    "{$field}.{$index}",
                    $nullableTypes,
                );
            }

            return;
        }

        Assert::assertFalse(array_is_list($actual), "{$endpoint} field [{$field}] must be an object.");
        $expectedKeys = array_keys($expected);
        $actualKeys = array_keys($actual);
        sort($expectedKeys);
        sort($actualKeys);
        Assert::assertSame($expectedKeys, $actualKeys, "{$endpoint} field [{$field}] has different keys.");

        foreach ($expected as $key => $expectedValue) {
            conformanceAssertShape(
                $expectedValue,
                $actual[$key],
                $endpoint,
                $path === '' ? (string) $key : "{$path}.{$key}",
                $nullableTypes,
            );
        }

        return;
    }

    Assert::assertTrue(
        conformanceHasType($actual, gettype($expected)),
        "{$endpoint} field [{$field}] must be a ".gettype($expected).'.',
    );

    if ($path === 'code') {
        Assert::assertSame($expected, $actual, "{$endpoint} field [{$field}] differs from the documented error code.");
    }

    if (str_ends_with($path, '_at')) {
        Assert::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $actual,
            "{$endpoint} field [{$field}] must be an ISO 8601 UTC timestamp with microseconds.",
        );
    }
}

function conformanceHasType(mixed $value, string $type): bool
{
    return match ($type) {
        'string' => is_string($value),
        'integer' => is_int($value),
        'double' => is_float($value) || is_int($value),
        'boolean' => is_bool($value),
        'array' => is_array($value) && array_is_list($value),
        'object' => is_array($value) && ! array_is_list($value),
        default => false,
    };
}

function conformanceStudent(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => UserRole::STUDENT,
        'department_id' => null,
        'password' => 'CorrectPassword123!',
    ], $overrides));
}

function conformanceHead(Department $department): User
{
    return User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
}

function conformanceImage(): UploadedFile
{
    $content = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC',
        true,
    );
    Assert::assertIsString($content, 'The conformance image fixture must decode.');

    return UploadedFile::fake()->createWithContent('contract.png', $content);
}

function conformanceDepartment(string $slug): Department
{
    return Department::query()->where('slug', $slug)->firstOrFail();
}

function conformanceAnalyzeGateway(
    Department $department,
    Category $category,
    ?KnowledgeArticle $article = null,
    array $triageOverrides = [],
    bool $fallback = false,
    ?DifyException $triageException = null,
): FakeDifyGateway {
    $passages = $article === null ? [] : [
        new RetrievedPassage(
            0.9,
            "[[A:{$article->id}]] External title\nVerified article passage",
            'document-'.$article->id,
            'external document',
            ['department_slug' => $department->slug],
        ),
    ];

    return new FakeDifyGateway(
        retrievalResult: new RetrievalResult($passages, 5),
        triageResult: new WorkflowResult(
            array_replace([
                'department_slug' => $department->slug,
                'category_key' => $category->key,
                'type' => RequestType::ISSUE->value,
                'priority' => RequestPriority::MEDIUM->value,
                'safety_risk' => false,
                'summary' => 'A safe summary',
                'needs_manual_review' => false,
            ], $triageOverrides),
            $fallback,
            $fallback ? null : 'succeeded',
            null,
            null,
            null,
            9,
            7,
        ),
        answerResult: new WorkflowResult([
            'answerable' => true,
            'steps' => ['Restart the device.'],
            'used_passage_ids' => $article === null ? [] : [(string) $article->id],
        ], false, 'succeeded', null, null, null, 6, 5),
        triageException: $triageException,
    );
}

function conformanceRequest(User $student, Department $department, array $overrides = []): ServiceRequest
{
    return ServiceRequest::query()->forceCreate(array_merge([
        'student_id' => $student->id,
        'title' => 'Conformance request',
        'description' => 'A request created for contract conformance.',
        'location' => null,
        'status' => RequestStatus::NEW,
        'type' => RequestType::ISSUE,
        'priority' => RequestPriority::MEDIUM,
        'current_department_id' => $department->id,
        'department_assigned_at' => now(),
        'redirect_count' => 0,
    ], $overrides));
}

function conformanceValidationKeys(string $document, string $endpoint): array
{
    preg_match('/^### Validation keys by endpoint\s*$(.*?)(?=^### |\z)/ms', $document, $section);
    Assert::assertNotEmpty($section, 'The contract must document validation keys by endpoint.');

    foreach (preg_split('/\R/', $section[1]) as $line) {
        if (preg_match('/^\|\s*`'.preg_quote($endpoint, '/').'`\s*\|\s*(.*?)\s*\|$/', trim($line), $row)) {
            preg_match_all('/`([^`]+)`/', $row[1], $matches);

            return $matches[1];
        }
    }

    Assert::fail("The contract has no validation-key row for [{$endpoint}].");

    return [];
}

function conformanceEndpointSummary(string $document): array
{
    preg_match('/^### Endpoint summary\s*$(.*?)(?=^### |\z)/ms', $document, $section);
    Assert::assertNotEmpty($section, 'The endpoint summary table is missing from docs/api-contract.md.');

    $summary = [];
    foreach (preg_split('/\R/', $section[1]) as $line) {
        if (! preg_match(
            '/^\|\s*`(GET|POST|PATCH|PUT) ([^`]+)`\s*\|\s*(yes|no)\s*\|\s*(.*?)\s*\|\s*(.*?)\s*\|$/',
            trim($line),
            $row,
        )) {
            continue;
        }

        preg_match_all('/\b([1-5]\d{2})\b/', $row[5], $errors);
        preg_match_all('/\b([1-5]\d{2})\b/', $row[4], $successes);
        $summary["{$row[1]} {$row[2]}"] = [
            'token' => $row[3],
            'success' => array_map('intval', $successes[1]),
            'errors' => array_map('intval', $errors[1]),
        ];
    }

    return $summary;
}

beforeEach(function () {
    Http::preventStrayRequests();
    Storage::fake('attachments');
    (new DepartmentSeeder)->run();
    (new CategorySeeder)->run();
});

test('marked response examples conform to real API responses', function () {
    $examples = conformanceExamples();
    Assert::assertStringContainsString(
        'This document is verified by `ContractConformanceTest`',
        file_get_contents(base_path('docs/api-contract.md')),
        'The contract must state that ContractConformanceTest verifies it.',
    );
    $nullable = [
        'data.0.description' => 'string',
        'data.1.description' => 'string',
        'data.2.description' => 'string',
        'request.location' => 'string',
        'request.suggested_department' => 'object',
        'request.type' => 'string',
        'request.category' => 'object',
        'request.attachment' => 'object',
        'request.priority' => 'string',
        'links.prev' => 'string',
        'links.next' => 'string',
        'meta.links.0.url' => 'string',
        'meta.links.2.url' => 'string',
    ];
    $student = conformanceStudent();
    $departments = Department::query()->orderBy('id')->get()->keyBy('slug');

    $registration = $this->postJson('/api/register', $examples['register-request'], ['Accept-Language' => 'en'])
        ->assertCreated();
    conformanceAssertShape($examples['register-201'], $registration->json(), 'POST /register');
    $token = $registration->json('token');

    $login = $this->postJson('/api/login', $examples['login-request'], ['Accept-Language' => 'en'])
        ->assertOk();
    conformanceAssertShape($examples['register-201'], $login->json(), 'POST /login');

    $invalidLogin = $this->postJson('/api/login', [
        ...$examples['login-request'],
        'password' => 'IncorrectPassword123!',
    ], ['Accept-Language' => 'en'])->assertUnauthorized();
    conformanceAssertShape(
        $examples['login-401-invalid-credentials'],
        $invalidLogin->json(),
        'POST /login',
    );
    conformanceAssertShape(
        $examples['error-401-invalid-credentials'],
        $invalidLogin->json(),
        'POST /login',
    );

    $userResponse = $this->withToken($token)->getJson('/api/user', ['Accept-Language' => 'en'])->assertOk();
    conformanceAssertShape($examples['user-200'], $userResponse->json(), 'GET /user');

    $profile = $this->withToken($token)->patchJson(
        '/api/user',
        $examples['profile-request'],
        ['Accept-Language' => 'en'],
    )->assertOk();
    conformanceAssertShape($examples['profile-200'], $profile->json(), 'PATCH /user');

    $passwordErrorStudent = conformanceStudent();
    $passwordError = $this->withToken($passwordErrorStudent->createToken('contract')->plainTextToken)
        ->putJson('/api/user/password', [
            ...$examples['password-request'],
            'current_password' => 'WrongPassword123!',
        ], ['Accept-Language' => 'en'])->assertUnprocessable();
    conformanceAssertShape(
        $examples['password-422-validation'],
        $passwordError->json(),
        'PUT /user/password',
    );

    Auth::forgetGuards();
    $this->withoutHeader('Authorization');
    $this->getJson('/api/departments', ['Accept-Language' => 'en'])->assertUnauthorized();
    Auth::forgetGuards();
    $departmentsResponse = $this->withToken($student->createToken('contract')->plainTextToken)
        ->getJson('/api/departments', ['Accept-Language' => 'en'])->assertOk();
    conformanceAssertShape($examples['departments-200'], $departmentsResponse->json(), 'GET /departments', nullableTypes: $nullable);

    $uploadStudent = conformanceStudent();
    $uploadToken = $uploadStudent->createToken('contract')->plainTextToken;
    Auth::forgetGuards();
    $upload = $this->withToken($uploadToken)->post('/api/uploads', [
        'image' => conformanceImage(),
    ], ['Accept' => 'application/json', 'Accept-Language' => 'en'])->assertCreated();
    conformanceAssertShape($examples['uploads-201'], $upload->json(), 'POST /uploads');

    $requestInput = $examples['requests-post-request'];
    $requestInput['department_id'] = $departments['it_support']->id;
    $requestInput['attachment_id'] = $upload->json('upload.id');
    $requestInput['analysis_id'] = AiResult::factory()->create([
        'student_id' => $uploadStudent->id,
        'rag_status' => 'answered',
        'suggested_department_id' => $departments['it_support']->id,
    ])->id;
    $requestResponse = $this->withToken($uploadToken)->postJson('/api/requests', $requestInput, [
        'Accept-Language' => 'en',
    ])->assertCreated();
    conformanceAssertShape($examples['requests-post-201'], $requestResponse->json(), 'POST /requests');

    $invalidRequestInput = $examples['requests-post-request'];
    $invalidRequestInput['department_id'] = $departments['it_support']->id;
    unset($invalidRequestInput['attachment_id']);
    unset($invalidRequestInput['analysis_id']);
    $invalidRequestInput['title'] = '';
    $invalidRequest = $this->withToken($uploadToken)->postJson('/api/requests', $invalidRequestInput, [
        'Accept-Language' => 'en',
    ])->assertUnprocessable();
    conformanceAssertShape($examples['requests-post-422'], $invalidRequest->json(), 'POST /requests');

    $invalidAnalysisInput = $examples['requests-post-request'];
    $invalidAnalysisInput['department_id'] = $departments['it_support']->id;
    unset($invalidAnalysisInput['attachment_id']);
    $invalidAnalysisInput['analysis_id'] = 999999;
    $invalidAnalysis = $this->withToken($uploadToken)->postJson('/api/requests', $invalidAnalysisInput, [
        'Accept-Language' => 'en',
    ])->assertUnprocessable();
    conformanceAssertShape(
        $examples['requests-post-422-analysis-id'],
        $invalidAnalysis->json(),
        'POST /requests',
    );

    $listStudent = conformanceStudent();
    $listDepartment = $departments['maintenance_facilities'];
    conformanceRequest($listStudent, $listDepartment, ['title' => 'Second listed request']);
    conformanceRequest($listStudent, $departments['it_support'], ['title' => 'First listed request']);
    Auth::forgetGuards();
    $listResponse = $this->withToken($listStudent->createToken('contract')->plainTextToken)
        ->getJson('/api/requests', ['Accept-Language' => 'en'])->assertOk();
    conformanceAssertShape(
        $examples['requests-get-200'],
        $listResponse->json(),
        'GET /requests',
        nullableTypes: $nullable,
    );

    $detailStudent = conformanceStudent();
    $detailToken = $detailStudent->createToken('contract')->plainTextToken;
    Auth::forgetGuards();
    $detailUpload = $this->withToken($detailToken)->post('/api/uploads', [
        'image' => conformanceImage(),
    ], ['Accept' => 'application/json'])->assertCreated();
    $detailInput = $examples['requests-post-request'];
    $detailInput['department_id'] = $departments['student_affairs']->id;
    $detailInput['attachment_id'] = $detailUpload->json('upload.id');
    $detailInput['location'] = null;
    unset($detailInput['analysis_id']);
    Auth::forgetGuards();
    $detailCreated = $this->withToken($detailToken)->postJson('/api/requests', $detailInput)
        ->assertCreated();
    $detailId = $detailCreated->json('request.id');
    $detailRequest = ServiceRequest::query()->findOrFail($detailId);
    $detailRequest->forceFill(['redirect_count' => 1])->save();
    $createdEvent = RequestEvent::query()->where('request_id', $detailId)->firstOrFail();
    DB::table('request_events')->where('id', $createdEvent->id)->update([
        'created_at' => now()->subMinutes(4),
    ]);
    RequestEvent::query()->forceCreate([
        'request_id' => $detailId,
        'event_type' => 'status_changed',
        'from_value' => 'new',
        'to_value' => 'in_progress',
        'is_internal' => false,
        'created_at' => now()->subMinutes(3),
    ]);
    RequestEvent::query()->forceCreate([
        'request_id' => $detailId,
        'event_type' => 'redirected',
        'from_value' => (string) $departments['it_support']->id,
        'to_value' => (string) $departments['student_affairs']->id,
        'is_internal' => false,
        'created_at' => now()->subMinutes(2),
    ]);
    RequestEvent::query()->forceCreate([
        'request_id' => $detailId,
        'event_type' => 'note',
        'reason' => 'Your request is being reviewed.',
        'is_internal' => false,
        'created_at' => now()->subMinute(),
    ]);

    $detailResponse = $this->withToken($detailToken)
        ->getJson("/api/requests/{$detailId}", ['Accept-Language' => 'en'])->assertOk();
    conformanceAssertShape(
        $examples['requests-show-200'],
        $detailResponse->json(),
        'GET /requests/{id}',
        nullableTypes: $nullable,
    );

    Auth::forgetGuards();
    $this->withoutHeader('Authorization');
    $unauthenticated = $this->getJson('/api/user', ['Accept-Language' => 'en'])->assertUnauthorized();
    conformanceAssertShape(
        $examples['error-401-unauthenticated'],
        $unauthenticated->json(),
        'GET /user',
    );
    $head = conformanceHead($departments['it_support']);
    Auth::forgetGuards();
    $forbidden = $this->withToken($head->createToken('contract')->plainTextToken)
        ->getJson('/api/departments', ['Accept-Language' => 'en'])->assertForbidden();
    conformanceAssertShape($examples['error-403-forbidden'], $forbidden->json(), 'GET /departments');

    $foreignRequest = conformanceRequest(conformanceStudent(), $departments['it_support']);
    Auth::forgetGuards();
    $foreign = $this->withToken(conformanceStudent()->createToken('contract')->plainTextToken)
        ->getJson("/api/requests/{$foreignRequest->id}", ['Accept-Language' => 'en'])->assertNotFound();
    conformanceAssertShape($examples['error-404-not-found'], $foreign->json(), 'GET /requests/{id}');

    $missingNamePayload = $examples['register-request'];
    unset($missingNamePayload['full_name']);
    $missingNamePayload['email'] = 'missing-name@ypu.edu.sy';
    $missingNamePayload['student_id'] = 'missing-name';
    $validation = $this->postJson('/api/register', $missingNamePayload, ['Accept-Language' => 'en'])
        ->assertUnprocessable();
    conformanceAssertShape(
        $examples['error-422-validation-failed'],
        $validation->json(),
        'POST /register',
    );

    $idempotencyStudent = conformanceStudent();
    $idempotencyToken = $idempotencyStudent->createToken('contract')->plainTextToken;
    $idempotencyKey = (string) Str::uuid();
    $idempotencyInput = [
        'title' => 'First idempotent request',
        'description' => 'A valid request to test idempotency.',
        'department_id' => $departments['it_support']->id,
    ];
    $this->withToken($idempotencyToken)->postJson('/api/requests', $idempotencyInput, [
        'Idempotency-Key' => $idempotencyKey,
    ])->assertCreated();
    $idempotencyError = $this->withToken($idempotencyToken)->postJson('/api/requests', [
        ...$idempotencyInput,
        'title' => 'A different request payload',
    ], ['Idempotency-Key' => $idempotencyKey, 'Accept-Language' => 'en'])->assertUnprocessable();
    conformanceAssertShape(
        $examples['error-422-idempotency-key-reused'],
        $idempotencyError->json(),
        'POST /requests',
    );

    Route::get('/api/conformance/server-error', fn () => throw new RuntimeException('Conformance-only exception.'));
    $serverError = $this->getJson('/api/conformance/server-error', ['Accept-Language' => 'en'])
        ->assertInternalServerError();
    conformanceAssertShape($examples['error-500-server-error'], $serverError->json(), 'API server error');

    preg_match('/^### Error codes\s*$(.*?)(?=^### |\z)/ms', file_get_contents(base_path('docs/api-contract.md')), $errorSection);
    Assert::assertNotEmpty($errorSection, 'The error-code table is missing from docs/api-contract.md.');
    preg_match_all(
        '/^\|\s*(\d{3})\s*\|\s*`([^`]+)`\s*\|/m',
        $errorSection[1],
        $errorRows,
        PREG_SET_ORDER,
    );
    $documentedCodes = [];
    foreach ($errorRows as [$row, $status, $code]) {
        Assert::assertArrayNotHasKey($code, $documentedCodes, "Duplicate error code [{$code}] in the contract.");
        $documentedCodes[$code] = (int) $status;
    }

    foreach ([
        'invalid_credentials' => 401,
        'unauthenticated' => 401,
        'forbidden' => 403,
        'not_found' => 404,
        'analysis_already_submitted' => 409,
        'analysis_not_answered' => 422,
        'validation_failed' => 422,
        'idempotency_key_reused' => 422,
        'too_many_requests' => 429,
        'server_error' => 500,
    ] as $code => $status) {
        Assert::assertSame($status, $documentedCodes[$code] ?? null, "Error code [{$code}] has the wrong documented status.");
        $example = collect($examples)->first(fn (array $body): bool => ($body['code'] ?? null) === $code);
        Assert::assertIsArray($example, "No marked JSON error example covers [{$code}].");
    }
});

test('solved-analysis contract error examples match real responses', function () {
    $examples = conformanceExamples();
    $student = conformanceStudent();
    $token = $student->createToken('contract')->plainTextToken;
    $notAnswered = AiResult::factory()->create([
        'student_id' => $student->id,
        'rag_status' => 'no_answer',
    ]);
    $submitted = AiResult::factory()->create([
        'student_id' => $student->id,
        'rag_status' => 'answered',
        'outcome' => 'submitted',
    ]);

    $notAnsweredResponse = $this->withToken($token)->postJson(
        "/api/analyses/{$notAnswered->id}/solved",
        [],
        ['Accept-Language' => 'en'],
    )->assertUnprocessable();
    conformanceAssertShape(
        $examples['analysis-solved-422-not-answered'],
        $notAnsweredResponse->json(),
        'POST /analyses/{id}/solved',
    );

    $submittedResponse = $this->withToken($token)->postJson(
        "/api/analyses/{$submitted->id}/solved",
        [],
        ['Accept-Language' => 'en'],
    )->assertConflict();
    conformanceAssertShape(
        $examples['analysis-solved-409-already-submitted'],
        $submittedResponse->json(),
        'POST /analyses/{id}/solved',
    );
});

test('version 1.4 documents solved analyses and optional request analysis links', function () {
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document);

    foreach ([
        '**Version 1.4**',
        '### Version 1.4 (2026-12-11)',
        '<!-- example: analyses-solved-request -->',
        '<!-- example: analyses-solved-204 -->',
        '<!-- example: requests-post-422-analysis-id -->',
        '`analysis_id`',
        '`errors.analysis_id`',
        '`analysis_not_answered`',
        '`analysis_already_submitted`',
    ] as $contractMarker) {
        Assert::assertStringContainsString($contractMarker, $document);
    }
});

test('analysis response examples conform to real responses produced through the fake Dify gateway', function () {
    $examples = conformanceExamples();
    $departments = Department::query()->orderBy('id')->get()->keyBy('slug');
    $categories = Category::query()->where('is_active', true)->get()->keyBy('key');
    $student = conformanceStudent();
    $token = $student->createToken('contract')->plainTextToken;
    $input = [
        'title' => 'Wi-Fi connection issue',
        'description' => 'The campus wireless network will not connect.',
        'location' => 'Building A',
    ];
    $article = KnowledgeArticleFactory::new()->create([
        'department_id' => $departments['it_support']->id,
        'title' => 'Verified setup guide',
        'content' => 'Follow the approved setup instructions.',
        'is_published' => true,
    ]);
    $manualDepartment = $departments['maintenance_facilities'];
    $manualArticle = KnowledgeArticleFactory::new()->create([
        'department_id' => $manualDepartment->id,
        'title' => 'Facilities guide',
        'content' => 'Follow the facilities guide.',
        'is_published' => true,
    ]);

    $runExample = function (string $example, array $payload, FakeDifyGateway $gateway) use ($token, $examples): void {
        app()->instance(DifyGateway::class, $gateway);
        Auth::forgetGuards();
        $response = $this->withToken($token)
            ->postJson('/api/requests/analyze', $payload, ['Accept-Language' => 'en'])
            ->assertOk();
        $expected = $examples[$example];
        conformanceAssertShape($expected, $response->json(), 'POST /requests/analyze');
        Assert::assertSame($expected['analysis']['status'], $response->json('analysis.status'));
        Assert::assertSame($expected['analysis']['mode'], $response->json('analysis.mode'));
        Assert::assertSame($expected['analysis']['solution']['status'], $response->json('analysis.solution.status'));
    };

    $runExample('analyze-auto-answered', $input, conformanceAnalyzeGateway(
        $departments['it_support'],
        $categories['accounts'],
        $article,
    ));

    $runExample('analyze-auto-no-answer', $input, conformanceAnalyzeGateway(
        $departments['it_support'],
        $categories['accounts'],
    ));

    $runExample('analyze-auto-safety', [
        ...$input,
        'title' => 'Gas leak in the laboratory',
    ], conformanceAnalyzeGateway(
        $departments['it_support'],
        $categories['accounts'],
    ));

    $runExample('analyze-auto-unavailable-ai-failure', [
        ...$input,
        'title' => 'Gas leak in the laboratory',
    ], conformanceAnalyzeGateway(
        $departments['it_support'],
        $categories['accounts'],
        triageException: new DifyException(DifyExceptionKind::Unreachable, 'private gateway error'),
    ));

    $runExample('analyze-auto-needs-manual-department', $input, conformanceAnalyzeGateway(
        $departments['it_support'],
        $categories['accounts'],
        triageOverrides: ['department_slug' => 'unknown-department'],
    ));

    $runExample('analyze-manual-answered', [
        ...$input,
        'department_id' => $manualDepartment->id,
    ], conformanceAnalyzeGateway(
        $manualDepartment,
        $categories['electricity'],
        $manualArticle,
    ));
});

test('documented validation keys exactly match real endpoint errors', function () {
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document);
    preg_match('/^### Validation keys by endpoint\s*$(.*?)(?=^### |\z)/ms', $document, $section);
    Assert::assertNotEmpty($section, 'The contract must document validation keys by endpoint.');
    preg_match_all(
        '/^\|\s*`((?:GET|POST|PATCH|PUT) [^`]+)`\s*\|/m',
        $section[1],
        $documentedEndpointRows,
    );
    Assert::assertSame([
        'POST /register',
        'POST /login',
        'GET /user',
        'POST /logout',
        'PATCH /user',
        'PUT /user/password',
        'GET /departments',
        'POST /uploads',
        'POST /requests/analyze',
        'POST /analyses/{id}/solved',
        'POST /requests',
        'GET /requests',
        'GET /requests/{id}',
        'GET /requests/{id}/attachment',
    ], $documentedEndpointRows[1], 'Validation-key table must cover each endpoint exactly once.');

    $student = conformanceStudent();
    $token = $student->createToken('contract')->plainTextToken;
    $requestInput = [
        'title' => [],
        'description' => '',
        'location' => [],
        'department_id' => 'not-an-id',
        'attachment_id' => 'not-a-uuid',
        'analysis_id' => 'not-an-integer',
    ];

    $responses = [
        'POST /register' => $this->postJson('/api/register', [], ['Accept-Language' => 'en']),
        'POST /login' => $this->postJson('/api/login', [], ['Accept-Language' => 'en']),
        'PATCH /user' => $this->withToken($token)->patchJson('/api/user', [], ['Accept-Language' => 'en']),
        'PUT /user/password' => $this->withToken($token)->putJson('/api/user/password', [], ['Accept-Language' => 'en']),
        'POST /uploads' => $this->withToken($token)->post('/api/uploads', [], [
            'Accept' => 'application/json',
            'Accept-Language' => 'en',
        ]),
        'POST /requests' => $this->withToken($token)->postJson('/api/requests', $requestInput, [
            'Idempotency-Key' => 'not-a-uuid',
            'Accept-Language' => 'en',
        ]),
        'POST /requests/analyze' => $this->withToken($token)->postJson(
            '/api/requests/analyze',
            $requestInput,
            ['Accept-Language' => 'en'],
        ),
        'GET /requests' => $this->withToken($token)->getJson('/api/requests?group=unknown', [
            'Accept-Language' => 'en',
        ]),
    ];

    foreach ($responses as $endpoint => $response) {
        $response->assertUnprocessable();
        $actualKeys = array_keys($response->json('errors', []));
        sort($actualKeys);
        $expectedKeys = conformanceValidationKeys($document, $endpoint);
        sort($expectedKeys);
        Assert::assertSame(
            $expectedKeys,
            $actualKeys,
            "{$endpoint} field [errors] differs from the documented validation keys.",
        );
    }
});

test('department and request enumerations match seeded data and are returned by real endpoints', function () {
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document);

    preg_match('/\| Department `slug` \|([^|]+)\|/', $document, $departmentRow);
    Assert::assertNotEmpty($departmentRow, 'The department slug enumeration is missing.');
    preg_match_all('/`([^`]+)`/', $departmentRow[1], $departmentValues);
    $seededSlugs = Department::query()->orderBy('id')->pluck('slug')->all();
    Assert::assertSame($seededSlugs, $departmentValues[1], 'Department slug enumeration differs from seeded departments.');

    $departmentCategories = [];
    foreach (Department::query()->orderBy('id')->get() as $department) {
        $departmentCategories[$department->slug] = Category::query()
            ->where('department_id', $department->id)
            ->orderBy('sort_order')
            ->pluck('key')
            ->all();
    }
    foreach ($departmentCategories as $slug => $keys) {
        $pattern = '/^\|\s*`'.preg_quote($slug, '/').'`\s*\|\s*(.*?)\s*\|$/m';
        Assert::assertMatchesRegularExpression($pattern, $document, "Category enumeration is missing department [{$slug}].");
        preg_match($pattern, $document, $row);
        preg_match_all('/`([^`]+)`/', $row[1], $values);
        Assert::assertSame($keys, $values[1], "Category keys for [{$slug}] differ from seeded categories.");
    }

    $expectedEnums = [
        'Request `status`' => array_map(fn (RequestStatus $case): string => $case->value, RequestStatus::cases()),
        'Request `type`' => array_map(fn (RequestType $case): string => $case->value, RequestType::cases()),
        'Request `priority`' => array_map(fn (RequestPriority $case): string => $case->value, RequestPriority::cases()),
        'Timeline event `type`' => ['created', 'status_changed', 'redirected', 'note'],
    ];
    foreach ($expectedEnums as $label => $values) {
        $pattern = '/^\|\s*'.preg_quote($label, '/').'\s*\|\s*(.*?)\s*\|$/m';
        Assert::assertMatchesRegularExpression($pattern, $document, "Enumeration [{$label}] is missing.");
        preg_match($pattern, $document, $row);
        preg_match_all('/`([^`]+)`/', $row[1], $documented);
        Assert::assertSame($values, $documented[1], "Enumeration [{$label}] differs from the application.");
    }

    $student = conformanceStudent();
    $token = $student->createToken('contract')->plainTextToken;
    $departmentsResponse = $this->withToken($token)->getJson('/api/departments')->assertOk();
    Assert::assertSame(
        $seededSlugs,
        array_column($departmentsResponse->json('data'), 'slug'),
        'GET /departments does not return all seeded department slugs.',
    );
    $reachable = ['status' => [], 'type' => [], 'priority' => []];
    $statuses = RequestStatus::cases();
    $types = RequestType::cases();
    $priorities = RequestPriority::cases();
    foreach ($statuses as $index => $status) {
        $request = conformanceRequest($student, conformanceDepartment('it_support'), [
            'status' => $status,
            'type' => $types[$index % count($types)],
            'priority' => $priorities[$index % count($priorities)],
        ]);
        $response = $this->withToken($token)->getJson("/api/requests/{$request->id}")->assertOk();
        $payload = $response->json('request');
        $reachable['status'][] = $payload['status'];
        $reachable['type'][] = $payload['type'];
        $reachable['priority'][] = $payload['priority'];
    }

    foreach (array_slice($types, count($statuses) % count($types)) as $type) {
        $request = conformanceRequest($student, conformanceDepartment('it_support'), ['type' => $type]);
        $reachable['type'][] = $this->withToken($token)->getJson("/api/requests/{$request->id}")
            ->assertOk()->json('request.type');
    }
    foreach (array_slice($priorities, count($statuses) % count($priorities)) as $priority) {
        $request = conformanceRequest($student, conformanceDepartment('it_support'), ['priority' => $priority]);
        $reachable['priority'][] = $this->withToken($token)->getJson("/api/requests/{$request->id}")
            ->assertOk()->json('request.priority');
    }

    foreach ($expectedEnums as $label => $documented) {
        $field = match ($label) {
            'Request `status`' => 'status',
            'Request `type`' => 'type',
            'Request `priority`' => 'priority',
            default => 'timeline',
        };
        if ($field !== 'timeline') {
            Assert::assertEqualsCanonicalizing(
                $documented,
                array_values(array_unique($reachable[$field])),
                "Request {$field} enumeration contains values not reachable through GET /requests/{id}.",
            );
        }
    }

    foreach ($departmentCategories as $slug => $keys) {
        $department = conformanceDepartment($slug);
        foreach ($keys as $key) {
            $category = Category::query()
                ->where('department_id', $department->id)
                ->where('key', $key)
                ->firstOrFail();
            $categoryRequest = conformanceRequest($student, $department, ['category_id' => $category->id]);
            $categoryResponse = $this->withToken($token)->getJson("/api/requests/{$categoryRequest->id}")
                ->assertOk();
            Assert::assertSame(
                $key,
                $categoryResponse->json('request.category.key'),
                "Category [{$key}] for [{$slug}] cannot be reached through GET /requests/{id}.",
            );
        }
    }

    $timelineRequest = conformanceRequest($student, conformanceDepartment('it_support'));
    foreach (['created', 'status_changed', 'redirected', 'note'] as $type) {
        RequestEvent::query()->forceCreate([
            'request_id' => $timelineRequest->id,
            'event_type' => $type,
            'from_value' => (string) conformanceDepartment('it_support')->id,
            'to_value' => $type === 'status_changed' ? 'in_progress' : (string) conformanceDepartment('student_affairs')->id,
            'reason' => $type === 'note' ? 'Visible student note.' : null,
            'is_internal' => false,
        ]);
    }
    $timeline = $this->withToken($token)->getJson("/api/requests/{$timelineRequest->id}")
        ->assertOk()->json('request.timeline');
    Assert::assertEqualsCanonicalizing(
        $expectedEnums['Timeline event `type`'],
        array_values(array_unique(array_column($timeline, 'type'))),
        'Every documented timeline event type must be reachable through the student detail endpoint.',
    );
});

test('endpoint summary access and success statuses match real guest student and head requests', function () {
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document);
    $summary = conformanceEndpointSummary($document);
    $departments = Department::query()->orderBy('id')->get()->keyBy('slug');
    $routes = [
        ['GET', '/api/user', 'GET /user'],
        ['POST', '/api/logout', 'POST /logout'],
        ['PATCH', '/api/user', 'PATCH /user'],
        ['PUT', '/api/user/password', 'PUT /user/password'],
        ['GET', '/api/departments', 'GET /departments'],
        ['POST', '/api/uploads', 'POST /uploads'],
        ['POST', '/api/requests/analyze', 'POST /requests/analyze'],
        ['POST', '/api/analyses/{id}/solved', 'POST /analyses/{id}/solved'],
        ['POST', '/api/requests', 'POST /requests'],
        ['GET', '/api/requests', 'GET /requests'],
        ['GET', '/api/requests/{id}', 'GET /requests/{id}'],
        ['GET', '/api/requests/{id}/attachment', 'GET /requests/{id}/attachment'],
    ];
    $expectedEndpoints = ['POST /register', 'POST /login', ...array_column($routes, 2)];
    Assert::assertSame($expectedEndpoints, array_keys($summary), 'Endpoint summary rows differ from the API endpoints.');
    $successes = [];

    foreach ($routes as [$method, $path, $endpoint]) {
        $student = conformanceStudent();
        $head = conformanceHead($departments['it_support']);
        $request = conformanceRequest($student, $departments['it_support']);
        $resourceId = $request->id;
        if ($path === '/api/analyses/{id}/solved') {
            $resourceId = AiResult::factory()->create([
                'student_id' => $student->id,
                'rag_status' => 'answered',
            ])->id;
        }
        if ($path === '/api/requests/{id}/attachment') {
            $uploadId = (string) Str::uuid();
            $attachmentPath = "conformance/{$uploadId}.png";
            Storage::disk('attachments')->put($attachmentPath, 'private image');
            DB::table('pending_uploads')->insert([
                'id' => $uploadId,
                'student_id' => $student->id,
                'path' => $attachmentPath,
                'mime' => 'image/png',
                'size' => 13,
                'expires_at' => now()->addDay(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $request->forceFill(['attachment_path' => $attachmentPath])->save();
        }
        $resolvedPath = str_replace('{id}', (string) $resourceId, $path);
        $studentToken = $student->createToken('contract')->plainTextToken;
        $headToken = $head->createToken('contract')->plainTextToken;
        $headers = ['Accept' => 'application/json'];

        Auth::forgetGuards();
        $this->withoutHeader('Authorization');
        $guestResponse = $this->json($method, $resolvedPath, [], $headers);
        Assert::assertSame(401, $guestResponse->status(), "{$method} {$path} must return 401 to a guest.");

        Auth::forgetGuards();
        $headResponse = $this->withToken($headToken)->json($method, $resolvedPath, [], $headers);
        Assert::assertSame(403, $headResponse->status(), "{$method} {$path} must return 403 to a department head.");

        $body = [];
        if ($path === '/api/user' && $method === 'PATCH') {
            $body = ['full_name' => 'Updated Conformance Student'];
        } elseif ($path === '/api/user/password') {
            $body = [
                'current_password' => 'CorrectPassword123!',
                'password' => 'NewPassword456!',
                'password_confirmation' => 'NewPassword456!',
            ];
        } elseif ($path === '/api/uploads') {
            $body = ['image' => conformanceImage()];
        } elseif ($path === '/api/requests/analyze') {
            $body = [
                'title' => 'Analysis summary example',
                'description' => 'A valid description for the endpoint summary test.',
            ];
            app()->instance(DifyGateway::class, new FakeDifyGateway);
        } elseif ($path === '/api/analyses/{id}/solved') {
            $body = [];
        } elseif ($path === '/api/requests') {
            $body = [
                'title' => 'Summary endpoint request',
                'description' => 'A valid request for endpoint summary validation.',
                'department_id' => $departments['it_support']->id,
            ];
        }

        Auth::forgetGuards();
        $studentResponse = $this->withToken($studentToken)->json($method, $resolvedPath, $body, $headers);
        $successes[$endpoint][] = $studentResponse->getStatusCode();
        Assert::assertContains(401, $summary[$endpoint]['errors'], "{$endpoint} must document guest authentication errors.");
        Assert::assertContains(403, $summary[$endpoint]['errors'], "{$endpoint} must document department-head access errors.");
        Assert::assertSame('yes', $summary[$endpoint]['token'], "{$endpoint} must require a student token.");
    }

    $registration = $this->postJson('/api/register', [
        'full_name' => 'Public Register Student',
        'email' => 'public-register@ypu.edu.sy',
        'student_id' => 'public-register',
        'password' => 'CorrectPassword123!',
        'password_confirmation' => 'CorrectPassword123!',
    ])->assertCreated();
    $successes['POST /register'][] = $registration->getStatusCode();
    $studentLogin = $this->postJson('/api/login', [
        'email' => 'public-register@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
    ])->assertOk();
    $successes['POST /login'][] = $studentLogin->getStatusCode();
    $headLogin = conformanceHead($departments['it_support']);
    $headLogin->forceFill(['password' => 'HeadPassword123!'])->save();
    $this->postJson('/api/login', [
        'email' => $headLogin->email,
        'password' => 'HeadPassword123!',
    ])->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
    $this->postJson('/api/login', [
        'email' => 'missing@ypu.edu.sy',
        'password' => 'WrongPassword123!',
    ])->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');

    $key = (string) Str::uuid();
    $replayStudent = conformanceStudent();
    $replayToken = $replayStudent->createToken('contract')->plainTextToken;
    $replayPayload = [
        'title' => 'Endpoint summary idempotency request',
        'description' => 'A request that is safely replayed.',
        'department_id' => $departments['it_support']->id,
    ];
    $this->withToken($replayToken)->postJson('/api/requests', $replayPayload, [
        'Idempotency-Key' => $key,
    ])->assertCreated();
    $replayResponse = $this->withToken($replayToken)->postJson('/api/requests', $replayPayload, [
        'Idempotency-Key' => $key,
    ])->assertOk();
    $successes['POST /requests'][] = $replayResponse->getStatusCode();

    foreach ($summary as $endpoint => $row) {
        $documentedSuccesses = $row['success'];
        $actualSuccesses = array_values(array_unique($successes[$endpoint] ?? []));
        sort($documentedSuccesses);
        sort($actualSuccesses);
        Assert::assertSame(
            $documentedSuccesses,
            $actualSuccesses,
            "{$endpoint} success statuses differ from the documented endpoint summary.",
        );
        $isPublic = in_array($endpoint, ['POST /register', 'POST /login'], true);
        Assert::assertSame($isPublic ? 'no' : 'yes', $row['token'], "{$endpoint} token requirement is incorrect.");
    }
});

test('request pagination ignores limit and uses the documented page and group parameters', function () {
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document);
    Assert::assertStringContainsString('`limit` is ignored', $document, 'GET /requests must document limit behavior.');
    Assert::assertStringContainsString('`page`', $document, 'GET /requests must document page behavior.');
    Assert::assertStringContainsString('`group`', $document, 'GET /requests must document group behavior.');

    $student = conformanceStudent();
    $department = conformanceDepartment('it_support');
    foreach (range(1, 16) as $number) {
        conformanceRequest($student, $department, ['title' => "Page request {$number}"]);
    }
    $token = $student->createToken('contract')->plainTextToken;

    $pageTwo = $this->withToken($token)->getJson('/api/requests?limit=1&page=2&group=active')
        ->assertOk();
    Assert::assertSame(2, $pageTwo->json('meta.current_page'), 'GET /requests field [page] must select page 2.');
    Assert::assertSame(15, $pageTwo->json('meta.per_page'), 'GET /requests field [limit] must not change the page size.');
    Assert::assertCount(1, $pageTwo->json('data'), 'GET /requests page 2 should contain the remaining seeded request.');

    foreach (['0', '-1', 'not-a-number'] as $page) {
        $response = $this->withToken($token)->getJson("/api/requests?page={$page}")->assertOk();
        Assert::assertSame(1, $response->json('meta.current_page'), "GET /requests field [page] {$page} should resolve to page 1.");
    }
});

test('documented rate limits match runtime limiters and a real 429 response', function () {
    $document = file_get_contents(base_path('docs/api-contract.md'));
    Assert::assertIsString($document);
    preg_match('/### Rate limits\s*(.*?)(?=^### |\z)/ms', $document, $section);
    Assert::assertNotEmpty($section, 'The contract rate-limit table is missing.');
    $rows = [];
    foreach (preg_split('/\R/', $section[1]) as $line) {
        if (preg_match('/^\|\s*`(POST|PATCH|PUT) ([^`]+)`\s*\|\s*(.*?)\s*\|\s*(.*?)\s*\|$/', trim($line), $row)) {
            $rows["{$row[1]} {$row[2]}"] = [$row[3], trim($row[4])];
        }
    }

    $student = conformanceStudent();
    $ip = '192.0.2.10';
    $email = ' STUDENT@YPU.EDU.SY ';
    $definitions = [
        'POST /register' => ['api-register', Request::create('/api/register', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]), 'client IP', $ip],
        'POST /login' => ['api-login', Request::create('/api/login', 'POST', ['email' => $email], [], [], ['REMOTE_ADDR' => $ip]), 'normalized email and client IP', 'student@ypu.edu.sy|'.$ip],
        'POST /requests/analyze' => ['request-analyze', Request::create('/api/requests/analyze', 'POST'), 'student', (string) $student->id],
        'POST /analyses/{id}/solved' => ['analysis-solved', Request::create('/api/analyses/1/solved', 'POST'), 'student', (string) $student->id],
        'POST /requests' => ['service-request-create', Request::create('/api/requests', 'POST'), 'student', (string) $student->id],
        'POST /uploads' => ['attachment-upload', Request::create('/api/uploads', 'POST'), 'student', (string) $student->id],
        'PATCH /user' => ['api-profile-update', Request::create('/api/user', 'PATCH'), 'student', (string) $student->id],
        'PUT /user/password' => ['api-password-update', Request::create('/api/user/password', 'PUT'), 'student', (string) $student->id],
    ];
    Assert::assertSame(array_keys($definitions), array_keys($rows), 'Rate-limit endpoints differ from the route limiters.');
    $resolvedLimits = [];

    foreach ($definitions as $endpoint => [$limiterName, $request, $countedPer, $expectedKey]) {
        $request->setUserResolver(fn () => $student);
        $resolver = app(RateLimiter::class)->limiter($limiterName);
        Assert::assertIsCallable($resolver, "{$endpoint} has no registered Laravel rate limiter.");
        $limit = $resolver($request);
        if ($endpoint === 'POST /requests/analyze') {
            Assert::assertSame('6 per minute; 30 per hour', $rows[$endpoint][0]);
            Assert::assertSame('student', preg_replace('/\s*\(.*$/', '', $rows[$endpoint][1]));
            Assert::assertIsArray($limit);
            Assert::assertCount(2, $limit);
            Assert::assertSame([6, 30], array_map(static fn ($entry): int => $entry->maxAttempts, $limit));
            Assert::assertSame([60, 3600], array_map(static fn ($entry): int => $entry->decaySeconds, $limit));
            Assert::assertSame(
                [(string) $student->id.'|minute', (string) $student->id.'|hour'],
                array_map(static fn ($entry): string => (string) $entry->key, $limit),
            );
            $resolvedLimits[$endpoint] = [$limiterName, $limit];

            continue;
        }
        $limitText = preg_match('/^(\d+) per (minute|hour)$/', $rows[$endpoint][0], $limitMatch);
        Assert::assertSame(1, $limitText, "{$endpoint} has an invalid documented limit.");
        $secondsPerUnit = $limitMatch[2] === 'hour' ? 3600 : 60;
        Assert::assertSame((int) $limitMatch[1], $limit->maxAttempts, "{$endpoint} documented limit count differs from Laravel.");
        Assert::assertSame($secondsPerUnit, $limit->decaySeconds, "{$endpoint} documented limit period differs from Laravel.");
        $documentedCountedPer = preg_replace('/\s*\(.*$/', '', $rows[$endpoint][1]);
        Assert::assertSame($countedPer, $documentedCountedPer, "{$endpoint} counted-per key differs from the contract.");
        Assert::assertSame($expectedKey, (string) $limit->key, "{$endpoint} runtime rate-limit key differs from the contract.");
        $resolvedLimits[$endpoint] = [$limiterName, $limit];
    }

    [$limiterName, $profileLimit] = $resolvedLimits['PATCH /user'];
    $rateLimiter = app(RateLimiter::class);
    $runtimeKey = md5($limiterName.$profileLimit->key);
    for ($attempt = 0; $attempt < $profileLimit->maxAttempts; $attempt++) {
        $rateLimiter->hit($runtimeKey, $profileLimit->decaySeconds);
    }
    $profileToken = $student->createToken('contract')->plainTextToken;
    $rateLimited = $this->withToken($profileToken)->patchJson('/api/user', [
        'full_name' => 'Rate Limited Student',
    ], ['Accept-Language' => 'en'])->assertTooManyRequests()->assertHeader('Retry-After');
    conformanceAssertShape(
        conformanceExamples()['error-429-too-many-requests'],
        $rateLimited->json(),
        'PATCH /user',
    );

    [$analyzeLimiterName, $analyzeLimits] = $resolvedLimits['POST /requests/analyze'];
    $minuteLimit = $analyzeLimits[0];
    $analyzeRuntimeKey = md5($analyzeLimiterName.$minuteLimit->key);
    $rateLimiter->clear($analyzeRuntimeKey);
    for ($attempt = 0; $attempt < $minuteLimit->maxAttempts; $attempt++) {
        $rateLimiter->hit($analyzeRuntimeKey, $minuteLimit->decaySeconds);
    }
    app()->instance(DifyGateway::class, new FakeDifyGateway);
    $analyzeToken = $student->createToken('contract')->plainTextToken;
    Auth::forgetGuards();
    $this->withToken($analyzeToken)->postJson('/api/requests/analyze', [
        'title' => 'Rate limit analysis',
        'description' => 'A valid description for rate limit testing.',
    ], ['Accept-Language' => 'en'])->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertJsonPath('code', 'too_many_requests');

    [$solvedLimiterName, $solvedLimit] = $resolvedLimits['POST /analyses/{id}/solved'];
    $solvedRuntimeKey = md5($solvedLimiterName.$solvedLimit->key);
    $rateLimiter->clear($solvedRuntimeKey);
    for ($attempt = 0; $attempt < $solvedLimit->maxAttempts; $attempt++) {
        $rateLimiter->hit($solvedRuntimeKey, $solvedLimit->decaySeconds);
    }
    $solvedAnalysis = AiResult::factory()->create([
        'student_id' => $student->id,
        'rag_status' => 'answered',
    ]);
    Auth::forgetGuards();
    $this->withToken($student->createToken('contract')->plainTextToken)
        ->postJson("/api/analyses/{$solvedAnalysis->id}/solved", [], ['Accept-Language' => 'en'])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertJsonPath('code', 'too_many_requests');

    [$registerLimiterName, $registerLimit] = $resolvedLimits['POST /register'];
    $registerRuntimeKey = md5($registerLimiterName.'127.0.0.1');
    $rateLimiter->clear($registerRuntimeKey);
    for ($attempt = 0; $attempt < $registerLimit->maxAttempts; $attempt++) {
        $rateLimiter->hit($registerRuntimeKey, $registerLimit->decaySeconds);
    }

    Auth::forgetGuards();
    $this->withoutHeader('Authorization')->postJson('/api/register', [
        'full_name' => 'Rate Limited Registration',
        'email' => 'rate-limit@ypu.edu.sy',
        'student_id' => 'rate-limit',
        'password' => 'CorrectPassword123!',
        'password_confirmation' => 'CorrectPassword123!',
    ], ['Accept-Language' => 'en'])->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertJsonPath('code', 'too_many_requests');
});
