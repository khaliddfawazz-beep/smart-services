<?php

use App\Enums\RagReason;
use App\Enums\RagStatus;
use App\Models\AiResult;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\ServiceRequest;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\RetrievalResult;
use App\Services\Dify\RetrievedPassage;
use App\Services\Dify\WorkflowResult;
use App\Services\Rag\RagInput;
use App\Services\Rag\RagService;
use Database\Factories\KnowledgeArticleFactory;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeDifyGateway;

function createRagArticle(Department $department, array $attributes = []): KnowledgeArticle
{
    return KnowledgeArticleFactory::new()->create(array_replace([
        'department_id' => $department->id,
        'title' => 'Database article title',
        'content' => 'Database article content',
        'is_published' => true,
    ], $attributes));
}

function makeRagPassage(
    KnowledgeArticle $article,
    float $score = 0.8,
    ?string $departmentSlug = null,
    ?string $content = null,
): RetrievedPassage {
    return new RetrievedPassage(
        $score,
        $content ?? "[[A:{$article->id}]] External chunk title\nArticle body from index",
        'external-document-'.$article->id,
        'external document',
        ['department_slug' => $departmentSlug ?? $article->department->slug],
    );
}

function ragOutput(array $usedIds, array $overrides = []): array
{
    return array_replace([
        'answerable' => true,
        'steps' => ['A verified answer step'],
        'used_passage_ids' => $usedIds,
    ], $overrides);
}

function ragServiceUsing(FakeDifyGateway $gateway): RagService
{
    app()->instance(DifyGateway::class, $gateway);

    return app(RagService::class);
}

function makeRagGateway(
    array $passages = [],
    ?WorkflowResult $answer = null,
    ?DifyException $retrievalException = null,
    ?DifyException $answerException = null,
    int $retrievalLatencyMs = 19,
): FakeDifyGateway {
    return new FakeDifyGateway(
        retrievalResult: new RetrievalResult($passages, $retrievalLatencyMs),
        answerResult: $answer ?? new WorkflowResult([], false, null, null, null, null, null, 23),
        retrievalException: $retrievalException,
        answerException: $answerException,
    );
}

test('safety risk blocks retrieval and an unknown department fails without a gateway call', function () {
    $gateway = makeRagGateway();
    $safetyBlocked = ragServiceUsing($gateway)->answer(new RagInput(
        'Dangerous question',
        'unknown-department',
        'en',
        true,
        41,
    ));

    expect($safetyBlocked->status)->toBe(RagStatus::SAFETY_BLOCKED)
        ->and($gateway->calls)->toBe([]);

    $invalidDepartment = ragServiceUsing($gateway)->answer(new RagInput(
        'Routine question',
        'missing-department',
        'en',
        false,
        41,
    ));

    expect($invalidDepartment->status)->toBe(RagStatus::FAILED)
        ->and($invalidDepartment->reason)->toBe(RagReason::INVALID_DEPARTMENT)
        ->and($gateway->calls)->toBe([]);
});

test('retrieval uses the normalized department slug, capped question, and configured top k', function () {
    $department = Department::factory()->create();
    config([
        'ai.rag.max_query_chars' => 8,
        'ai.rag.top_k' => 6,
    ]);
    $gateway = makeRagGateway();

    ragServiceUsing($gateway)->answer(new RagInput(
        'Question longer than the query limit',
        '  '.mb_strtoupper($department->slug).' ',
        'invalid-locale',
        false,
        73,
    ));

    expect($gateway->calls)->toHaveCount(1)
        ->and($gateway->calls[0]['method'])->toBe('retrieve')
        ->and($gateway->calls[0]['arguments'])->toBe(['Question', $department->slug, 6]);
});

test('retrieval validation drops mismatches malformed markers stale articles and low scores', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $published = createRagArticle($department, ['title' => 'Published source']);
    $foreign = createRagArticle($otherDepartment, ['title' => 'Foreign source']);
    $unpublished = createRagArticle($department, [
        'title' => 'Unpublished source',
        'is_published' => false,
    ]);
    config(['ai.rag.min_score' => 0.6]);

    $passages = [
        makeRagPassage($published, 0.9, $otherDepartment->slug),
        new RetrievedPassage(0.9, 'No article marker here', null, null, ['department_slug' => $department->slug]),
        new RetrievedPassage(0.9, '[[A:999999]] Missing article\nBody', null, null, ['department_slug' => $department->slug]),
        makeRagPassage($foreign, 0.9, $department->slug),
        makeRagPassage($unpublished, 0.9, $department->slug),
        makeRagPassage($published, 0.59, $department->slug),
        makeRagPassage($published, 0.6, '  '.mb_strtoupper($department->slug).' '),
    ];
    $gateway = makeRagGateway(
        $passages,
        new WorkflowResult(ragOutput([(string) $published->id]), false, 'succeeded', 'answer-run', null, 0.2, 9, 23),
    );
    $result = ragServiceUsing($gateway)->answer(new RagInput('Question', $department->slug, 'ar', false, 9));

    expect($result->stats)->toMatchArray([
        'retrieved' => 7,
        'usedForAnswer' => 1,
        'departmentMismatch' => 1,
        'unknownMarker' => 1,
        'belowThreshold' => 1,
        'stale' => 3,
    ])
        ->and($result->stats['topScore'])->toBe(0.6)
        ->and($result->status)->toBe(RagStatus::ANSWERED);
});

test('threshold can be configured and a threshold-only empty retrieval gives below threshold without answering', function () {
    $department = Department::factory()->create();
    $article = createRagArticle($department);
    config(['ai.rag.min_score' => 0.75]);
    $gateway = makeRagGateway([makeRagPassage($article, 0.749)]);

    $result = ragServiceUsing($gateway)->answer(new RagInput('Question', $department->slug, 'ar', false, 1));

    expect($result->status)->toBe(RagStatus::NO_ANSWER)
        ->and($result->reason)->toBe(RagReason::BELOW_THRESHOLD)
        ->and($result->stats['belowThreshold'])->toBe(1)
        ->and($gateway->calls)->toHaveCount(1)
        ->and($gateway->calls[0]['method'])->toBe('retrieve');
});

test('no surviving passages gives no passages when drops have different reasons', function () {
    $department = Department::factory()->create();
    $article = createRagArticle($department);
    $gateway = makeRagGateway([
        makeRagPassage($article, 0.9, 'different-department'),
        new RetrievedPassage(0.9, 'No marker', null, null, ['department_slug' => $department->slug]),
    ]);

    $result = ragServiceUsing($gateway)->answer(new RagInput('Question', $department->slug, 'ar', false, 1));

    expect($result->status)->toBe(RagStatus::NO_ANSWER)
        ->and($result->reason)->toBe(RagReason::NO_PASSAGES)
        ->and($gateway->calls)->toHaveCount(1);
});

test('answer workflow receives best unique passages with database titles and marker-free capped bodies', function () {
    $department = Department::factory()->create();
    $first = createRagArticle($department, ['title' => 'عنوان قاعدة البيانات']);
    $second = createRagArticle($department, ['title' => 'Database title two']);
    $third = createRagArticle($department, ['title' => 'Database title three']);
    config([
        'ai.rag.max_query_chars' => 10,
        'ai.rag.top_k' => 4,
        'ai.rag.max_passages_to_answer' => 2,
        'ai.rag.max_passage_chars' => 9,
    ]);
    $passages = [
        makeRagPassage($first, 0.7, content: "[[A:{$first->id}]] External title one\nFirst body is long"),
        makeRagPassage($second, 0.95, content: "[[A:{$second->id}]] External title two\nSecond body is long"),
        makeRagPassage($third, 0.8, content: "[[A:{$third->id}]] External title three\nThird body is long"),
        makeRagPassage($first, 0.99, content: "[[A:{$first->id}]] Better duplicate title\nBest duplicate body"),
    ];
    $gateway = makeRagGateway(
        $passages,
        new WorkflowResult(ragOutput([(string) $second->id, (string) $first->id]), false, 'succeeded', 'answer-run', null, 0.2, 9, 23),
    );

    ragServiceUsing($gateway)->answer(new RagInput(
        'Question much too long',
        ' '.$department->slug.' ',
        'unsupported',
        false,
        88,
    ));

    expect($gateway->calls)->toHaveCount(2)
        ->and($gateway->calls[0]['arguments'])->toBe(['Question m', $department->slug, 4])
        ->and($gateway->calls[1]['arguments'][0])->toBe('Question m')
        ->and($gateway->calls[1]['arguments'][2])->toBe('ar')
        ->and($gateway->calls[1]['arguments'][3])->toBe('student-88');

    $sentPassages = json_decode($gateway->calls[1]['arguments'][1], true, flags: JSON_THROW_ON_ERROR);

    expect($sentPassages)->toHaveCount(2)
        ->and($sentPassages[0])->toMatchArray([
            'id' => (string) $first->id,
            'title' => 'عنوان قاعدة البيانات',
            'text' => 'Best dupl',
        ])
        ->and($sentPassages[1])->toMatchArray([
            'id' => (string) $second->id,
            'title' => 'Database title two',
            'text' => 'Second bo',
        ])
        ->and($gateway->calls[1]['arguments'][1])->not->toContain('\\u')
        ->and($gateway->calls[1]['arguments'][1])->not->toContain('External title');
});

test('answer success sanitizes steps and returns unique sources in first citation order', function () {
    $department = Department::factory()->create();
    $first = createRagArticle($department, ['title' => 'First database title']);
    $second = createRagArticle($department, ['title' => 'Second database title']);
    $gateway = makeRagGateway(
        [makeRagPassage($first, 0.8), makeRagPassage($second, 0.9)],
        new WorkflowResult(
            ragOutput([(string) $second->id, (string) $first->id, (string) $second->id], [
                'steps' => ['  first step  ', 14, '', ' second step '],
            ]),
            false,
            'succeeded',
            'workflow-42',
            null,
            0.25,
            21,
            29,
        ),
    );
    config([
        'ai.rag.max_steps' => 2,
        'ai.rag.max_step_chars' => 8,
    ]);

    $result = ragServiceUsing($gateway)->answer(new RagInput('Question', $department->slug, 'en', false, 34));

    expect($result->status)->toBe(RagStatus::ANSWERED)
        ->and($result->reason)->toBeNull()
        ->and($result->steps)->toBe(['first st', 'second s'])
        ->and($result->sources)->toHaveCount(2)
        ->and($result->sources[0]->articleId)->toBe($second->id)
        ->and($result->sources[0]->title)->toBe('Second database title')
        ->and($result->sources[0]->score)->toBe(0.9)
        ->and($result->sources[1]->articleId)->toBe($first->id)
        ->and($result->sources[1]->title)->toBe('First database title')
        ->and($result->workflowRunId)->toBe('workflow-42')
        ->and($result->totalTokens)->toBe(21)
        ->and($result->retrievalLatencyMs)->toBe(19)
        ->and($result->answerLatencyMs)->toBe(29);
});

test('answer workflow declines, empty steps, or invalid citations never return unsupported steps', function () {
    $department = Department::factory()->create();
    $article = createRagArticle($department);
    $cases = [
        [ragOutput([(string) $article->id], ['answerable' => false]), RagReason::MODEL_DECLINED],
        [ragOutput([(string) $article->id], ['steps' => []]), RagReason::INVALID_CITATIONS],
        [ragOutput([]), RagReason::INVALID_CITATIONS],
        [ragOutput(['999999']), RagReason::INVALID_CITATIONS],
    ];

    foreach ($cases as [$output, $reason]) {
        $gateway = makeRagGateway(
            [makeRagPassage($article)],
            new WorkflowResult($output, false, 'succeeded', null, null, null, null, 23),
        );
        $result = ragServiceUsing($gateway)->answer(new RagInput('Question', $department->slug, 'ar', false, 1));

        expect($result->status)->toBe(RagStatus::NO_ANSWER)
            ->and($result->reason)->toBe($reason)
            ->and($result->steps)->toBe([])
            ->and($result->sources)->toBe([]);
    }
});

test('fallback and malformed answer output produce failed results', function () {
    $department = Department::factory()->create();
    $article = createRagArticle($department);

    $fallback = ragServiceUsing(makeRagGateway(
        [makeRagPassage($article)],
        new WorkflowResult([], true, null, 'fallback-run', null, null, null, 23),
    ))->answer(new RagInput('Question', $department->slug, 'ar', false, 1));
    $invalidOutput = ragServiceUsing(makeRagGateway(
        [makeRagPassage($article)],
        new WorkflowResult(['answerable' => true], false, null, null, null, null, null, 23),
    ))->answer(new RagInput('Question', $department->slug, 'ar', false, 1));

    expect($fallback->status)->toBe(RagStatus::FAILED)
        ->and($fallback->reason)->toBe(RagReason::FALLBACK)
        ->and($fallback->workflowRunId)->toBe('fallback-run')
        ->and($invalidOutput->status)->toBe(RagStatus::FAILED)
        ->and($invalidOutput->reason)->toBe(RagReason::INVALID_OUTPUT);
});

test('Dify exceptions from retrieval and answer are returned as failed results for every kind', function () {
    $department = Department::factory()->create();
    $article = createRagArticle($department);

    foreach (DifyExceptionKind::cases() as $kind) {
        $retrievalException = new DifyException($kind, 'Retrieval unavailable', latencyMs: 31);
        $retrievalGateway = makeRagGateway(retrievalException: $retrievalException);
        $retrievalResult = ragServiceUsing($retrievalGateway)
            ->answer(new RagInput('Question', $department->slug, 'ar', false, 1));

        expect($retrievalResult->status)->toBe(RagStatus::FAILED)
            ->and($retrievalResult->reason)->toBe(RagReason::DIFY_ERROR)
            ->and($retrievalResult->errorKind)->toBe($kind)
            ->and($retrievalResult->retrievalLatencyMs)->toBe(31)
            ->and($retrievalGateway->calls)->toHaveCount(1);

        $answerException = new DifyException($kind, 'Answer unavailable', latencyMs: 37, workflowRunId: 'failed-answer');
        $answerGateway = makeRagGateway(
            [makeRagPassage($article)],
            answerException: $answerException,
        );
        $answerResult = ragServiceUsing($answerGateway)
            ->answer(new RagInput('Question', $department->slug, 'ar', false, 1));

        expect($answerResult->status)->toBe(RagStatus::FAILED)
            ->and($answerResult->reason)->toBe(RagReason::DIFY_ERROR)
            ->and($answerResult->errorKind)->toBe($kind)
            ->and($answerResult->retrievalLatencyMs)->toBe(19)
            ->and($answerResult->answerLatencyMs)->toBe(37)
            ->and($answerResult->workflowRunId)->toBe('failed-answer')
            ->and($answerGateway->calls)->toHaveCount(2);
    }
});

test('empty question throws and service failures otherwise do not escape', function () {
    $department = Department::factory()->create();

    expect(fn () => ragServiceUsing(makeRagGateway())
        ->answer(new RagInput('', $department->slug, 'ar', false, 1)))
        ->toThrow(InvalidArgumentException::class);
});

test('rag analysis writes no rows and logs only status reason and latencies', function () {
    $department = Department::factory()->create();
    $article = createRagArticle($department, ['title' => 'PRIVATE ARTICLE TITLE']);
    $beforeArticles = KnowledgeArticle::query()->count();
    $beforeRequests = ServiceRequest::query()->count();
    $beforeAiResults = AiResult::query()->count();
    Log::spy();

    $gateway = makeRagGateway([
        makeRagPassage($article, 0.9, 'wrong-department', "[[A:{$article->id}]] SECRET PASSAGE"),
        makeRagPassage($article, 0.9, '  '.mb_strtoupper($department->slug).' ', "[[A:{$article->id}]] SECRET PASSAGE"),
    ], new WorkflowResult(ragOutput([(string) $article->id], [
        'steps' => ['SECRET ANSWER STEP'],
    ]), false, 'succeeded', null, null, null, null, 23));
    $result = ragServiceUsing($gateway)->answer(new RagInput(
        'SECRET QUESTION',
        $department->slug,
        'ar',
        false,
        77,
    ));

    expect($result->status)->toBe(RagStatus::ANSWERED)
        ->and(KnowledgeArticle::query()->count())->toBe($beforeArticles)
        ->and(ServiceRequest::query()->count())->toBe($beforeRequests)
        ->and(AiResult::query()->count())->toBe($beforeAiResults);

    Log::shouldNotHaveReceived('warning');
    Log::shouldHaveReceived('info')->once()->with(
        'RAG answer completed.',
        Mockery::on(fn (array $context): bool => $context === [
            'status' => 'answered',
            'reason' => null,
            'retrieval_latency_ms' => 19,
            'answer_latency_ms' => 23,
        ]),
    );
});
