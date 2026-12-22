<?php

use App\Enums\RequestPriority;
use App\Enums\RequestType;
use App\Enums\UserRole;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\User;
use App\Services\AnalyzeServiceRequest;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\RetrievalResult;
use App\Services\Dify\RetrievedPassage;
use App\Services\Dify\WorkflowResult;
use App\Services\Rag\RagInput;
use App\Services\Rag\RagService;
use App\Services\Triage\SafetyKeywordDetector;
use App\Services\Triage\TriageInput;
use App\Services\Triage\TriageService;
use Database\Factories\KnowledgeArticleFactory;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeDifyGateway;

function analyzeStudent(): User
{
    return User::factory()->create(['role' => UserRole::STUDENT]);
}

function analyzeInput(array $overrides = []): array
{
    return array_replace([
        'title' => 'Wi-Fi issue',
        'description' => 'The campus wireless network will not connect.',
        'location' => 'Building A',
    ], $overrides);
}

function analyzeTriageOutput(Department $department, Category $category, array $overrides = []): array
{
    return array_replace([
        'department_slug' => $department->slug,
        'category_key' => $category->key,
        'type' => RequestType::ISSUE->value,
        'priority' => RequestPriority::MEDIUM->value,
        'safety_risk' => false,
        'summary' => 'A safe summary',
        'needs_manual_review' => false,
    ], $overrides);
}

function analyzeArticle(Department $department): KnowledgeArticle
{
    return KnowledgeArticleFactory::new()->create([
        'department_id' => $department->id,
        'title' => 'Verified setup guide',
        'content' => 'Follow the approved setup instructions.',
        'is_published' => true,
    ]);
}

function analyzeGateway(
    Department $department,
    Category $category,
    ?KnowledgeArticle $article = null,
    array $triageOverrides = [],
    array $answerOverrides = [],
    ?DifyException $triageException = null,
): FakeDifyGateway {
    $passages = $article === null ? [] : [
        new RetrievedPassage(
            0.9,
            "[[A:{$article->id}]] External title\nVerified passage body",
            'document-'.$article->id,
            'external document',
            ['department_slug' => $department->slug],
        ),
    ];

    return new FakeDifyGateway(
        retrievalResult: new RetrievalResult($passages, 4),
        triageResult: new WorkflowResult(
            analyzeTriageOutput($department, $category, $triageOverrides),
            false,
            'succeeded',
            'triage-run',
            null,
            0.01,
            11,
            8,
        ),
        answerResult: new WorkflowResult(
            array_replace([
                'answerable' => true,
                'steps' => ['Restart the device.'],
                'used_passage_ids' => $article === null ? [] : [(string) $article->id],
            ], $answerOverrides),
            false,
            'succeeded',
            'answer-run',
            null,
            0.01,
            7,
            6,
        ),
        triageException: $triageException,
    );
}

function useAnalyzeGateway(FakeDifyGateway $gateway): void
{
    app()->instance(DifyGateway::class, $gateway);
}

beforeEach(function () {
    Http::preventStrayRequests();
    $this->seed([DepartmentSeeder::class, CategorySeeder::class]);
});

test('analyze validates required text lengths and optional department ids', function () {
    $student = analyzeStudent();
    $token = $student->createToken('analyze')->plainTextToken;

    $this->withToken($token)->postJson('/api/requests/analyze', [
        'description' => 'A valid description for analysis.',
    ])->assertUnprocessable()->assertJsonValidationErrors(['title']);

    $this->withToken($token)->postJson('/api/requests/analyze', [
        'title' => 'Valid title',
    ])->assertUnprocessable()->assertJsonValidationErrors(['description']);

    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'description' => 'Too short',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['description']);

    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'department_id' => 999999,
    ]))->assertUnprocessable()->assertJsonValidationErrors(['department_id']);
});

test('analyze requires a student token and rejects department heads', function () {
    $this->postJson('/api/requests/analyze', analyzeInput())
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');

    $head = User::factory()->create(['role' => UserRole::DEPARTMENT_HEAD]);
    $this->withToken($head->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput())
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

test('analyze auto mode answers and persists private analysis details for its caller', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $article = analyzeArticle($department);
    $gateway = analyzeGateway($department, $category, $article);
    useAnalyzeGateway($gateway);

    $response = $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput(), ['Accept-Language' => 'en'])
        ->assertOk();

    $analysis = $response->json('analysis');
    expect(array_keys($analysis))->toBe([
        'id',
        'status',
        'mode',
        'safety_risk',
        'needs_manual_department',
        'suggestion',
        'solution',
    ])
        ->and(array_keys($analysis['suggestion']))->toBe([
            'department',
            'category',
            'type',
            'priority',
            'summary',
        ])
        ->and(array_keys($analysis['solution']))->toBe(['status', 'steps', 'sources'])
        ->and($analysis['status'])->toBe('success')
        ->and($analysis['mode'])->toBe('auto')
        ->and($analysis['safety_risk'])->toBeFalse()
        ->and($analysis['needs_manual_department'])->toBeFalse()
        ->and($analysis['suggestion']['department']['id'])->toBe($department->id)
        ->and($analysis['suggestion']['department']['slug'])->toBe($department->slug)
        ->and($analysis['suggestion']['category']['key'])->toBe($category->key)
        ->and($analysis['suggestion']['type'])->toBe('issue')
        ->and($analysis['suggestion']['priority'])->toBe('medium')
        ->and($analysis['suggestion']['summary'])->toBe('A safe summary')
        ->and($analysis['solution'])->toBe([
            'status' => 'answered',
            'steps' => ['Restart the device.'],
            'sources' => [[
                'article_id' => $article->id,
                'title' => 'Verified setup guide',
            ]],
        ])
        ->and($gateway->calls)->toHaveCount(3)
        ->and($gateway->calls[0]['method'])->toBe('runTriage')
        ->and($gateway->calls[0]['arguments'][0])->toBe(
            "Title: Wi-Fi issue\nDescription: The campus wireless network will not connect.\nLocation: Building A",
        )
        ->and($gateway->calls[1]['method'])->toBe('retrieve')
        ->and($gateway->calls[1]['arguments'][0])->toBe(
            "Wi-Fi issue\nThe campus wireless network will not connect.",
        )
        ->and($gateway->calls[1]['arguments'][1])->toBe($department->slug)
        ->and($gateway->calls[2]['method'])->toBe('runAnswer')
        ->and($gateway->calls[2]['arguments'][2])->toBe('en');

    $row = AiResult::query()->findOrFail($analysis['id']);
    $otherStudent = analyzeStudent();

    expect($row->student_id)->toBe($student->id)
        ->and($row->input_text)->toBe(
            "Title: Wi-Fi issue\nDescription: The campus wireless network will not connect.\nLocation: Building A",
        )
        ->and($row->raw_response)->toEqual(analyzeTriageOutput($department, $category))
        ->and($row->suggested_department_id)->toBe($department->id)
        ->and($row->suggested_category_id)->toBe($category->id)
        ->and($row->suggested_type)->toBe('issue')
        ->and($row->suggested_priority)->toBe('medium')
        ->and($row->summary)->toBe('A safe summary')
        ->and($row->rag_status)->toBe('answered')
        ->and($row->rag_answer)->toBe('Restart the device.')
        ->and($row->rag_sources)->toEqual([['article_id' => $article->id, 'score' => 0.9]])
        ->and($row->mode)->toBe('auto')
        ->and($row->safety_risk)->toBeFalse()
        ->and($row->needs_manual_department)->toBeFalse()
        ->and($row->prompt_version)->toBe('v1')
        ->and($row->tokens_input)->toBeNull()
        ->and($row->tokens_output)->toBeNull()
        ->and($row->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($row->outcome)->toBeNull()
        ->and($row->parsed_data['mode'])->toBe('auto')
        ->and($row->parsed_data['total_tokens'])->toBe(18)
        ->and($row->parsed_data)->toHaveKeys(['triage_ms', 'retrieve_ms', 'answer_ms', 'total_ms'])
        ->and($row->parsed_data['triage_ms'])->toBeInt()
        ->and($row->parsed_data['retrieve_ms'])->toBeInt()
        ->and($row->parsed_data['answer_ms'])->toBeInt()
        ->and($row->parsed_data['total_ms'])->toBeInt()
        ->and(AiResult::query()->where('student_id', $otherStudent->id)->count())->toBe(0);
});

test('analyze maps no-answer, safety, and manual-review decisions without leaking internals', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $token = $student->createToken('analyze')->plainTextToken;

    $noAnswerGateway = analyzeGateway($department, $category);
    useAnalyzeGateway($noAnswerGateway);
    $noAnswer = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    $noAnswerRow = AiResult::query()->findOrFail($noAnswer->json('analysis.id'));
    expect($noAnswer->json('analysis.solution'))->toMatchArray([
        'status' => 'no_answer',
        'steps' => [],
        'sources' => [],
    ])
        ->and($noAnswerRow->parsed_data['retrieve_ms'])->toBe(4)
        ->and($noAnswerRow->parsed_data['answer_ms'])->toBeNull();

    $safetyGateway = analyzeGateway($department, $category);
    useAnalyzeGateway($safetyGateway);
    $safety = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'title' => 'Gas leak in the laboratory',
    ]))->assertOk();
    expect($safety->json('analysis.safety_risk'))->toBeTrue()
        ->and($safety->json('analysis.solution.status'))->toBe('safety_blocked')
        ->and($safety->json('analysis.solution.steps'))->toBe([])
        ->and($safetyGateway->calls)->toHaveCount(1)
        ->and($safetyGateway->calls[0]['method'])->toBe('runTriage');

    $lateSafetyGateway = analyzeGateway($department, $category);
    useAnalyzeGateway($lateSafetyGateway);
    $lateSafety = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'description' => str_repeat('ordinary report ', 130).'gas leak reported at the end.',
    ]))->assertOk();
    expect($lateSafety->json('analysis.safety_risk'))->toBeTrue()
        ->and($lateSafety->json('analysis.solution.status'))->toBe('safety_blocked')
        ->and($lateSafetyGateway->calls)->toHaveCount(1);

    $triageSafetyGateway = analyzeGateway($department, $category, triageOverrides: [
        'safety_risk' => true,
    ]);
    useAnalyzeGateway($triageSafetyGateway);
    $triageSafety = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    expect($triageSafety->json('analysis.safety_risk'))->toBeTrue()
        ->and($triageSafety->json('analysis.solution.status'))->toBe('safety_blocked')
        ->and($triageSafety->json('analysis.solution.steps'))->toBe([])
        ->and($triageSafetyGateway->calls)->toHaveCount(1);

    $manualReviewGateway = analyzeGateway($department, $category, triageOverrides: [
        'needs_manual_review' => true,
    ]);
    useAnalyzeGateway($manualReviewGateway);
    $manualReview = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    expect($manualReview->json('analysis.needs_manual_department'))->toBeTrue()
        ->and($manualReview->json('analysis.solution.status'))->toBe('unavailable')
        ->and($manualReviewGateway->calls)->toHaveCount(1);

    $unknownDepartmentGateway = analyzeGateway($department, $category, triageOverrides: [
        'department_slug' => 'unknown-department',
    ]);
    useAnalyzeGateway($unknownDepartmentGateway);
    $unknownDepartment = $this->withToken($token)
        ->postJson('/api/requests/analyze', analyzeInput())
        ->assertOk();
    expect($unknownDepartment->json('analysis.status'))->toBe('success')
        ->and($unknownDepartment->json('analysis.needs_manual_department'))->toBeTrue()
        ->and($unknownDepartment->json('analysis.suggestion.department'))->toBeNull()
        ->and($unknownDepartment->json('analysis.solution.status'))->toBe('unavailable')
        ->and($unknownDepartmentGateway->calls)->toHaveCount(1);

    foreach (['confidence', 'score', 'matched_safety_terms', 'raw_response', 'retrieved'] as $privateKey) {
        expect($safety->getContent())->not->toContain('"'.$privateKey.'"');
    }
});

test('analyze reports triage failures and fallbacks as unavailable while retaining pre-check safety', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $token = $student->createToken('analyze')->plainTextToken;
    $exception = new DifyException(DifyExceptionKind::Unreachable, 'private gateway failure');
    $failedGateway = analyzeGateway(
        $department,
        $category,
        triageException: $exception,
    );
    useAnalyzeGateway($failedGateway);

    $failed = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'description' => 'Gas leak reported by students.',
    ]))->assertOk();
    $failedRow = AiResult::query()->findOrFail($failed->json('analysis.id'));
    expect($failed->json('analysis'))->toMatchArray([
        'status' => 'unavailable',
        'safety_risk' => true,
        'needs_manual_department' => true,
        'solution' => [
            'status' => 'safety_blocked',
            'steps' => [],
            'sources' => [],
        ],
    ])
        ->and($failedRow->parsed_data)->toHaveKeys(['triage_ms', 'retrieve_ms', 'answer_ms', 'total_ms'])
        ->and($failedRow->parsed_data['triage_ms'])->toBeInt()
        ->and($failedRow->parsed_data['retrieve_ms'])->toBeNull()
        ->and($failedRow->parsed_data['answer_ms'])->toBeNull()
        ->and($failedRow->parsed_data['total_ms'])->toBeInt()
        ->and($failedGateway->calls)->toHaveCount(1)
        ->and($failedGateway->calls[0]['method'])->toBe('runTriage');

    $fallbackGateway = analyzeGateway($department, $category);
    $fallbackGatewayResult = new WorkflowResult(
        ['fallback' => true],
        true,
        null,
        null,
        null,
        null,
        null,
        3,
    );
    $fallbackGateway = new FakeDifyGateway(triageResult: $fallbackGatewayResult);
    useAnalyzeGateway($fallbackGateway);
    $fallback = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'description' => 'Gas leak reported by students.',
    ]))->assertOk();

    expect($fallback->json('analysis.status'))->toBe('unavailable')
        ->and($fallback->json('analysis.needs_manual_department'))->toBeTrue()
        ->and($fallback->json('analysis.safety_risk'))->toBeTrue()
        ->and($fallback->json('analysis.solution.status'))->toBe('safety_blocked')
        ->and($fallback->json('analysis.solution.steps'))->toBe([])
        ->and($fallbackGateway->calls)->toHaveCount(1)
        ->and($fallbackGateway->calls[0]['method'])->toBe('runTriage');
});

test('manual analysis skips triage and uses the selected department unless safety blocks it', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'maintenance_facilities')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $article = analyzeArticle($department);
    $gateway = analyzeGateway($department, $category, $article);
    useAnalyzeGateway($gateway);
    $token = $student->createToken('analyze')->plainTextToken;

    $response = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'department_id' => $department->id,
    ]))->assertOk();

    expect($response->json('analysis.status'))->toBe('success')
        ->and($response->json('analysis.mode'))->toBe('manual')
        ->and($response->json('analysis.needs_manual_department'))->toBeFalse()
        ->and($response->json('analysis.suggestion.department.id'))->toBe($department->id)
        ->and($response->json('analysis.suggestion.department.slug'))->toBe($department->slug)
        ->and($response->json('analysis.suggestion.category'))->toBeNull()
        ->and($response->json('analysis.suggestion.type'))->toBeNull()
        ->and($response->json('analysis.suggestion.priority'))->toBeNull()
        ->and($response->json('analysis.suggestion.summary'))->toBeNull()
        ->and($response->json('analysis.solution.status'))->toBe('answered')
        ->and($gateway->calls)->toHaveCount(2)
        ->and($gateway->calls[0]['method'])->toBe('retrieve')
        ->and($gateway->calls[0]['arguments'][1])->toBe($department->slug);

    $safetyGateway = analyzeGateway($department, $category, $article);
    useAnalyzeGateway($safetyGateway);
    $blocked = $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput([
        'title' => 'Fire near the workshop',
        'department_id' => $department->id,
    ]))->assertOk();
    $blockedRow = AiResult::query()->findOrFail($blocked->json('analysis.id'));

    expect($blocked->json('analysis.safety_risk'))->toBeTrue()
        ->and($blocked->json('analysis.needs_manual_department'))->toBeFalse()
        ->and($blocked->json('analysis.solution.status'))->toBe('safety_blocked')
        ->and($blocked->json('analysis.solution.steps'))->toBe([])
        ->and($blockedRow->parsed_data['triage_ms'])->toBeNull()
        ->and($blockedRow->parsed_data['retrieve_ms'])->toBeNull()
        ->and($blockedRow->parsed_data['answer_ms'])->toBeNull()
        ->and($safetyGateway->calls)->toBe([]);
});

test('analyze skips RAG when the remaining configured budget is too small', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $gateway = new class(triageResult: new WorkflowResult(analyzeTriageOutput($department, $category), false, 'succeeded', null, null, null, 10, 4)) extends FakeDifyGateway
    {
        public function runTriage(
            string $studentText,
            string $catalogJson,
            string $user,
            ?float $timeoutSeconds = null,
        ): WorkflowResult {
            usleep(20_000);

            return parent::runTriage($studentText, $catalogJson, $user, $timeoutSeconds);
        }
    };
    config([
        'ai.analyze.max_total_seconds' => 0.005,
        'ai.analyze.min_seconds_for_rag' => 0.005,
    ]);
    useAnalyzeGateway($gateway);

    $response = $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput())
        ->assertOk();

    expect($response->json('analysis.solution.status'))->toBe('unavailable')
        ->and(AiResult::query()->latest('id')->value('rag_status'))->toBe('skipped')
        ->and($gateway->calls)->toHaveCount(1);
});

test('analysis Dify timeouts are bounded by an injectable total budget clock', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $article = analyzeArticle($department);
    $now = 0.0;
    $timeouts = [];
    $gatewayWithClock = new FakeDifyGateway(
        retrievalResult: new RetrievalResult([
            new RetrievedPassage(
                0.9,
                "[[A:{$article->id}]] External title\nVerified passage body",
                'document-'.$article->id,
                'external document',
                ['department_slug' => $department->slug],
            ),
        ], 4),
        triageResult: new WorkflowResult(analyzeTriageOutput($department, $category), false, 'succeeded', null, null, null, 11, 8),
        answerResult: new WorkflowResult([
            'answerable' => true,
            'steps' => ['Restart the device.'],
            'used_passage_ids' => [(string) $article->id],
        ], false, 'succeeded', null, null, null, 7, 6),
        onCall: static function (string $method, ?float $timeout) use (&$now, &$timeouts): void {
            $timeouts[] = $timeout;
            $now += 2.0;
        },
    );
    config([
        'ai.analyze.max_total_seconds' => 10,
        'ai.analyze.min_seconds_for_rag' => 1,
        'dify.timeouts.triage_workflow' => 15,
        'dify.timeouts.retrieve' => 8,
        'dify.timeouts.answer_workflow' => 25,
    ]);
    useAnalyzeGateway($gatewayWithClock);
    app()->instance(AnalyzeServiceRequest::class, new AnalyzeServiceRequest(
        app(TriageService::class),
        app(RagService::class),
        app(SafetyKeywordDetector::class),
        static function () use (&$now): float {
            return $now;
        },
    ));

    $response = $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput())
        ->assertOk();

    expect($response->json('analysis.solution.status'))->toBe('answered')
        ->and($gatewayWithClock->calls)->toHaveCount(3)
        ->and($timeouts)->toBe([10.0, 8.0, 6.0]);
});

test('analysis skips RAG when triage consumes the injectable remaining budget', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $now = 0.0;
    $gateway = new FakeDifyGateway(
        triageResult: new WorkflowResult(analyzeTriageOutput($department, $category), false, 'succeeded', null, null, null, 11, 8),
        onCall: static function () use (&$now): void {
            $now += 4.5;
        },
    );
    config([
        'ai.analyze.max_total_seconds' => 5,
        'ai.analyze.min_seconds_for_rag' => 1,
        'dify.timeouts.triage_workflow' => 15,
    ]);
    useAnalyzeGateway($gateway);
    app()->instance(AnalyzeServiceRequest::class, new AnalyzeServiceRequest(
        app(TriageService::class),
        app(RagService::class),
        app(SafetyKeywordDetector::class),
        static function () use (&$now): float {
            return $now;
        },
    ));

    $response = $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput())
        ->assertOk();

    expect($response->json('analysis.solution.status'))->toBe('unavailable')
        ->and(AiResult::query()->latest('id')->value('rag_status'))->toBe('skipped')
        ->and($gateway->calls)->toHaveCount(1)
        ->and($gateway->calls[0]['timeout'])->toBe(5.0);
});

test('analysis deadline and Dify timeout defaults are configured', function () {
    $aiConfig = file_get_contents(config_path('ai.php'));
    $difyConfig = require config_path('dify.php');

    expect($aiConfig)->toContain("'max_total_seconds' => (float) env('AI_ANALYZE_MAX_TOTAL_SECONDS', 30)")
        ->toContain("'min_seconds_for_rag' => (float) env('AI_ANALYZE_MIN_SECONDS_FOR_RAG', 8)")
        ->and($difyConfig['timeouts']['retrieve'])->toBe(8)
        ->and($difyConfig['timeouts']['triage_workflow'])->toBe(15)
        ->and($difyConfig['timeouts']['answer_workflow'])->toBe(25);
});

test('unexpected analysis exceptions are logged without message and still persist a failed response', function () {
    $student = analyzeStudent();
    Log::spy();
    $triage = Mockery::mock(TriageService::class);
    $triage->shouldReceive('analyze')
        ->once()
        ->with(Mockery::type(TriageInput::class), $student->id, Mockery::type(Closure::class))
        ->andThrow(new RuntimeException('PRIVATE STUDENT DESCRIPTION'));
    app()->instance(TriageService::class, $triage);

    $response = $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput([
            'description' => 'PRIVATE STUDENT DESCRIPTION',
        ]))->assertOk();
    $row = AiResult::query()->findOrFail($response->json('analysis.id'));

    expect($response->json('analysis.status'))->toBe('unavailable')
        ->and($row->status)->toBe('failed')
        ->and($response->getContent())->not->toContain('PRIVATE STUDENT DESCRIPTION');

    Log::shouldHaveReceived('error')->once()->with(
        'Request analysis failed unexpectedly.',
        Mockery::on(fn (array $context): bool => ($context['exception_class'] ?? null) === RuntimeException::class
            && ! str_contains(json_encode($context), 'PRIVATE STUDENT DESCRIPTION')),
    );
});

test('analyze rate limits are configurable and return Retry-After', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    useAnalyzeGateway(analyzeGateway($department, $category, triageOverrides: [
        'needs_manual_review' => true,
    ]));
    config([
        'ai.analyze.rate_limits.per_minute' => 2,
        'ai.analyze.rate_limits.per_hour' => 10,
    ]);
    $token = $student->createToken('analyze')->plainTextToken;

    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

test('analyze applies its hourly limit independently from the per-minute limit', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    useAnalyzeGateway(analyzeGateway($department, $category, triageOverrides: [
        'needs_manual_review' => true,
    ]));
    config([
        'ai.analyze.rate_limits.per_minute' => 100,
        'ai.analyze.rate_limits.per_hour' => 2,
    ]);
    $token = $student->createToken('analyze')->plainTextToken;

    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())->assertOk();
    $this->withToken($token)->postJson('/api/requests/analyze', analyzeInput())
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

test('unexpected RAG exceptions are converted to unavailable and stored as failed analyses', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $gateway = analyzeGateway($department, $category);
    useAnalyzeGateway($gateway);
    $rag = Mockery::mock(RagService::class);
    $rag->shouldReceive('answer')
        ->once()
        ->with(Mockery::type(RagInput::class), Mockery::type(Closure::class))
        ->andThrow(new RuntimeException('PRIVATE RAG ERROR'));
    app()->instance(RagService::class, $rag);
    Log::spy();

    $response = $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', analyzeInput())
        ->assertOk();
    $row = AiResult::query()->findOrFail($response->json('analysis.id'));

    expect($response->json('analysis.status'))->toBe('unavailable')
        ->and($response->json('analysis.solution.status'))->toBe('unavailable')
        ->and($row->status)->toBe('failed')
        ->and($row->error_message)->toBe(RuntimeException::class)
        ->and($response->getContent())->not->toContain('PRIVATE RAG ERROR');
});

test('analysis logs contain operational fields only and no student or answer text', function () {
    $student = analyzeStudent();
    $department = Department::query()->where('slug', 'it_support')->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $article = analyzeArticle($department);
    useAnalyzeGateway(analyzeGateway($department, $category, $article));
    Log::spy();

    $this->withToken($student->createToken('analyze')->plainTextToken)
        ->postJson('/api/requests/analyze', [
            'title' => 'PRIVATE_ANALYSIS_TITLE',
            'description' => 'PRIVATE_ANALYSIS_DESCRIPTION and enough characters.',
        ])->assertOk();

    $privateValues = [
        'PRIVATE_ANALYSIS_TITLE',
        'PRIVATE_ANALYSIS_DESCRIPTION',
        'A safe summary',
        'Restart the device.',
        'Verified setup guide',
    ];
    $safeContext = function (array $context) use ($privateValues): bool {
        $allowedKeys = array_diff(
            array_keys($context),
            [
                'analysis_id',
                'status',
                'mode',
                'rag_status',
                'rag_reason',
                'reason',
                'latency_ms',
                'triage_latency_ms',
                'rag_retrieval_latency_ms',
                'rag_answer_latency_ms',
                'retrieval_latency_ms',
                'answer_latency_ms',
                'triage_ms',
                'retrieve_ms',
                'answer_ms',
                'total_ms',
            ],
        );
        $encoded = json_encode($context);

        foreach ($privateValues as $privateValue) {
            if (str_contains($encoded, $privateValue)) {
                return false;
            }
        }

        return $allowedKeys === [];
    };

    $analysisContext = static fn (array $context): bool => $safeContext($context)
        && isset($context['analysis_id'])
        && array_key_exists('triage_ms', $context)
        && array_key_exists('retrieve_ms', $context)
        && array_key_exists('answer_ms', $context)
        && array_key_exists('total_ms', $context);

    Log::shouldHaveReceived('info')->with(
        'Request analysis completed.',
        Mockery::on($analysisContext),
    )->once();
    Log::shouldHaveReceived('info')->with('Triage analysis completed.', Mockery::on($safeContext))->once();
    Log::shouldHaveReceived('info')->with('RAG answer completed.', Mockery::on($safeContext))->once();
});
