<?php

use App\Services\Dify\DifyClient;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\BadRequest;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\Exceptions\InvalidOutput;
use App\Services\Dify\Exceptions\NotConfigured;
use App\Services\Dify\Exceptions\RateLimited;
use App\Services\Dify\Exceptions\ServerError;
use App\Services\Dify\Exceptions\Unauthorized;
use App\Services\Dify\Exceptions\Unreachable;
use App\Services\Dify\Exceptions\WorkflowFailed;
use App\Services\Dify\RetrievalResult;
use App\Services\Dify\RetrievedPassage;
use App\Services\Dify\WorkflowResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\FakeDifyGateway;

beforeEach(function (): void {
    config([
        'dify.base_url' => 'https://dify.test/v1',
        'dify.triage_app_key' => 'triage-test-key',
        'dify.answer_app_key' => 'answer-test-key',
        'dify.knowledge_key' => 'knowledge-test-key',
        'dify.dataset_id' => 'dataset-test-id',
        'dify.timeouts.connect' => 5,
        'dify.timeouts.retrieve' => 8,
        'dify.timeouts.triage_workflow' => 12,
        'dify.timeouts.answer_workflow' => 15,
    ]);
});

function captureDifyException(callable $operation): DifyException
{
    try {
        $operation();
    } catch (DifyException $exception) {
        return $exception;
    }

    throw new RuntimeException('The operation did not throw a Dify exception.');
}

function successfulWorkflowResponse(string $result, array $extraData = []): array
{
    return [
        'data' => array_merge([
            'outputs' => ['result' => $result],
            'status' => 'succeeded',
        ], $extraData),
    ];
}

test('each missing Dify setting throws NotConfigured naming only its config key', function (): void {
    Http::fake();

    $client = app(DifyClient::class);
    $cases = [
        ['dify.base_url', fn () => $client->retrieve('query', 'it_support')],
        ['dify.knowledge_key', fn () => $client->retrieve('query', 'it_support')],
        ['dify.dataset_id', fn () => $client->retrieve('query', 'it_support')],
        ['dify.triage_app_key', fn () => $client->runTriage('text', '{}', 'user')],
        ['dify.answer_app_key', fn () => $client->runAnswer('question', '[]', 'ar', 'user')],
    ];

    foreach ($cases as [$configKey, $operation]) {
        config([$configKey => '']);

        $exception = captureDifyException($operation);

        expect($exception)->toBeInstanceOf(NotConfigured::class)
            ->and($exception->getMessage())->toContain($configKey)
            ->and($exception->getMessage())->not->toContain('test-key');

        config([
            'dify.base_url' => 'https://dify.test/v1',
            'dify.triage_app_key' => 'triage-test-key',
            'dify.answer_app_key' => 'answer-test-key',
            'dify.knowledge_key' => 'knowledge-test-key',
            'dify.dataset_id' => 'dataset-test-id',
        ]);
    }

    Http::assertNothingSent();
});

test('retrieval sends the mandatory department filter and preserves Arabic query text', function (): void {
    Http::fake([
        '*' => Http::response(['records' => []]),
    ]);

    $query = 'النت مقطوع في مخبر 3';
    $result = app(DifyGateway::class)->retrieve($query, '  it_support  ', 7);

    Http::assertSent(function (Request $request) use ($query): bool {
        $body = $request->data();

        return $request->url() === 'https://dify.test/v1/datasets/dataset-test-id/retrieve'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer knowledge-test-key')
            && $body['query'] === $query
            && $body['retrieval_model']['search_method'] === 'semantic_search'
            && $body['retrieval_model']['reranking_enable'] === false
            && $body['retrieval_model']['top_k'] === 7
            && $body['retrieval_model']['score_threshold_enabled'] === false
            && $body['retrieval_model']['metadata_filtering_conditions'] === [
                'logical_operator' => 'and',
                'conditions' => [[
                    'name' => 'department_slug',
                    'comparison_operator' => 'is',
                    'value' => 'it_support',
                ]],
            ];
    });

    expect($result)->toBeInstanceOf(RetrievalResult::class)
        ->and($result->passages)->toBe([])
        ->and($result->latencyMs)->toBeGreaterThanOrEqual(0)
        ->and(config('dify.timeouts'))->toMatchArray([
            'connect' => 5,
            'retrieve' => 8,
            'triage_workflow' => 12,
            'answer_workflow' => 15,
        ]);
});

test('retrieval parses both metadata shapes and trims all string values', function (): void {
    Http::fake([
        '*' => Http::response([
            'records' => [
                [
                    'score' => 0.91,
                    'segment' => [
                        'content' => 'معلومات الشبكة',
                        'document' => [
                            'id' => 'doc-1',
                            'name' => 'شبكة',
                            'doc_metadata' => [
                                'department_slug' => ' it_support ',
                                'source' => ' handbook ',
                            ],
                        ],
                    ],
                ],
                [
                    'score' => 0.72,
                    'segment' => [
                        'content' => 'حل آخر',
                        'document' => [
                            'id' => 'doc-2',
                            'name' => 'دليل',
                            'doc_metadata' => [
                                ['name' => 'department_slug', 'value' => ' student_affairs '],
                                ['name' => 'source', 'value' => ' student guide '],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $result = app(DifyClient::class)->retrieve('شبكة', 'it_support');

    expect($result->passages)->toHaveCount(2)
        ->and($result->passages[0])->toBeInstanceOf(RetrievedPassage::class)
        ->and($result->passages[0]->score)->toBe(0.91)
        ->and($result->passages[0]->content)->toBe('معلومات الشبكة')
        ->and($result->passages[0]->documentId)->toBe('doc-1')
        ->and($result->passages[0]->documentName)->toBe('شبكة')
        ->and($result->passages[0]->metadata)->toBe([
            'department_slug' => 'it_support',
            'source' => 'handbook',
        ])
        ->and($result->passages[1]->metadata)->toBe([
            'department_slug' => 'student_affairs',
            'source' => 'student guide',
        ]);
});

test('retrieval accepts an empty records list', function (): void {
    Http::fake(['*' => Http::response(['records' => []])]);

    expect(app(DifyClient::class)->retrieve('query', 'it_support')->passages)->toBe([]);
});

test('retrieval rejects a missing records member', function (): void {
    Http::fake(['*' => Http::response(['unexpected' => []])]);

    expect(fn () => app(DifyClient::class)->retrieve('query', 'it_support'))
        ->toThrow(InvalidOutput::class);
});

test('retrieval rejects an empty department slug before making a request', function (): void {
    Http::fake();

    expect(fn () => app(DifyClient::class)->retrieve('query', " \t\n "))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

test('workflow requests use the correct keys, inputs, response mode, and user', function (): void {
    Http::fake([
        '*' => Http::response(successfulWorkflowResponse('{"ok":true}')),
    ]);

    $gateway = app(DifyGateway::class);
    $triage = $gateway->runTriage('النت مقطوع', '{"departments":[]}', 'student-1');
    $answer = $gateway->runAnswer('ما كلمة مرور Wi-Fi؟', '[{"content":"اتصل بالدعم"}]', 'ar', 'student-2');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dify.test/v1/workflows/run'
        && $request->hasHeader('Authorization', 'Bearer triage-test-key')
        && $request->data() === [
            'inputs' => [
                'student_text' => 'النت مقطوع',
                'department_catalog' => '{"departments":[]}',
            ],
            'response_mode' => 'blocking',
            'user' => 'student-1',
        ]);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dify.test/v1/workflows/run'
        && $request->hasHeader('Authorization', 'Bearer answer-test-key')
        && $request->data() === [
            'inputs' => [
                'question' => 'ما كلمة مرور Wi-Fi؟',
                'passages' => '[{"content":"اتصل بالدعم"}]',
                'locale' => 'ar',
            ],
            'response_mode' => 'blocking',
            'user' => 'student-2',
        ]);

    expect($triage)->toBeInstanceOf(WorkflowResult::class)
        ->and($answer)->toBeInstanceOf(WorkflowResult::class);
});

test('workflow result decodes JSON and fenced JSON and preserves optional fields', function (): void {
    $responseBody = successfulWorkflowResponse(
        "```json\n{\"fallback\":true,\"answer\":\"اتصل بالدعم\"}\n```",
        [
            'workflow_run_id' => 'run-1',
            'task_id' => 'task-1',
            'elapsed_time' => 1.25,
            'total_tokens' => 24,
        ],
    );
    Http::fake(['*' => function () use (&$responseBody) {
        return Http::response($responseBody);
    }]);

    $result = app(DifyClient::class)->runAnswer('question', '[]', 'ar', 'student');

    expect($result->output)->toBe(['fallback' => true, 'answer' => 'اتصل بالدعم'])
        ->and($result->usedFallback)->toBeTrue()
        ->and($result->status)->toBe('succeeded')
        ->and($result->workflowRunId)->toBe('run-1')
        ->and($result->taskId)->toBe('task-1')
        ->and($result->elapsedTimeSeconds)->toBe(1.25)
        ->and($result->totalTokens)->toBe(24)
        ->and($result->latencyMs)->toBeGreaterThanOrEqual(0);

    $responseBody = ['data' => ['outputs' => ['result' => '{"answer":"done"}']]];

    $result = app(DifyClient::class)->runTriage('text', '{}', 'student');

    expect($result->output)->toBe(['answer' => 'done'])
        ->and($result->status)->toBeNull()
        ->and($result->workflowRunId)->toBeNull()
        ->and($result->taskId)->toBeNull()
        ->and($result->elapsedTimeSeconds)->toBeNull()
        ->and($result->totalTokens)->toBeNull()
        ->and($result->usedFallback)->toBeFalse();
});

test('workflow result rejects invalid JSON, a JSON list, and a missing result', function (): void {
    $body = [];
    Http::fake(['*' => function () use (&$body) {
        return Http::response($body);
    }]);

    foreach ([
        ['data' => ['outputs' => ['result' => 'not JSON']]],
        ['data' => ['outputs' => ['result' => '["not","an","object"]']]],
        ['data' => ['outputs' => ['other' => '{}']]],
        ['data' => ['outputs' => []]],
        ['data' => ['outputs' => 'invalid']],
    ] as $body) {
        expect(fn () => app(DifyClient::class)->runTriage('text', '{}', 'student'))
            ->toThrow(InvalidOutput::class);
    }
});

test('workflow status failures become WorkflowFailed with sanitized service errors', function (): void {
    $studentText = 'PRIVATE STUDENT TEXT';
    Http::fake([
        '*' => Http::response([
            'data' => [
                'status' => 'failed',
                'error' => "Workflow rejected {$studentText}",
                'outputs' => ['result' => '{"fallback":true}'],
            ],
        ]),
    ]);

    $exception = captureDifyException(
        fn () => app(DifyClient::class)->runTriage($studentText, '{}', 'student'),
    );

    expect($exception)->toBeInstanceOf(WorkflowFailed::class)
        ->and($exception->kind)->toBe(DifyExceptionKind::WorkflowFailed)
        ->and($exception->getMessage())->not->toContain($studentText);
});

test('401 and 403 errors are classified as unauthorized and other 4xx as sanitized bad requests', function (): void {
    $status = 401;
    $responseBody = ['message' => 'denied'];
    Log::spy();
    Http::fake(['*' => function () use (&$responseBody, &$status) {
        return Http::response($responseBody, $status);
    }]);

    foreach ([401, 403] as $status) {
        $exception = captureDifyException(
            fn () => app(DifyClient::class)->retrieve('query', 'it_support'),
        );

        expect($exception)->toBeInstanceOf(Unauthorized::class)
            ->and($exception->status)->toBe($status);
    }

    $secret = 'knowledge-test-key';
    $studentText = 'PRIVATE STUDENT TEXT';
    $status = 422;
    $responseBody = ['message' => "Invalid request: {$secret}; {$studentText}"];

    $exception = captureDifyException(
        fn () => app(DifyClient::class)->runTriage($studentText, '{}', 'student'),
    );

    expect($exception)->toBeInstanceOf(BadRequest::class)
        ->and($exception->getMessage())->toContain('Invalid request')
        ->and($exception->getMessage())->not->toContain($secret)
        ->and($exception->getMessage())->not->toContain($studentText);

    Log::shouldHaveReceived('warning')->times(3)->withArgs(function (string $message, array $context) use ($secret, $studentText): bool {
        $serialized = json_encode([$message, $context]);

        return array_keys($context) === [
            'kind',
            'http_status',
            'endpoint',
            'latency_ms',
            'workflow_run_id',
            'task_id',
        ]
            && ! str_contains($serialized, $secret)
            && ! str_contains($serialized, $studentText)
            && ! str_contains($serialized, 'Authorization');
    });
});

test('429 responses preserve Retry-After when present and never retry', function (): void {
    $headers = ['Retry-After' => '9'];
    Http::fake(['*' => function () use (&$headers) {
        return Http::response(['message' => 'slow down'], 429, $headers);
    }]);

    foreach ([[['Retry-After' => '9'], 9], [[], null]] as $index => [$headers, $retryAfter]) {
        $exception = captureDifyException(
            fn () => app(DifyClient::class)->runAnswer('question', '[]', 'ar', 'student'),
        );

        expect($exception)->toBeInstanceOf(RateLimited::class)
            ->and($exception->retryAfterSeconds)->toBe($retryAfter);

        Http::assertSentCount($index + 1);
    }
});

test('retrieval retries 5xx once while workflows are not retried', function (): void {
    $status = 500;
    Http::fake(['*' => function () use (&$status) {
        return Http::response(['message' => 'temporary'], $status);
    }]);

    foreach ([500, 503] as $index => $status) {
        expect(fn () => app(DifyClient::class)->retrieve('query', 'it_support'))
            ->toThrow(ServerError::class);

        Http::assertSentCount(2 + (3 * $index));

        expect(fn () => app(DifyClient::class)->runAnswer('question', '[]', 'ar', 'student'))
            ->toThrow(ServerError::class);

        Http::assertSentCount(3 + (3 * $index));
    }
});

test('deadline-bounded retrieval does not retry beyond its per-call timeout', function (): void {
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;

        throw new ConnectionException('timeout');
    });

    expect(fn () => app(DifyClient::class)->retrieve(
        'query',
        'it_support',
        timeoutSeconds: 0.25,
    ))->toThrow(Unreachable::class);

    expect($attempts)->toBe(1);
});

test('connection failures are unreachable, retrieval retries once, and logs omit secrets and student text', function (): void {
    $key = 'triage-test-key';
    $studentText = 'PRIVATE STUDENT TEXT';
    Log::spy();
    $attempts = 0;
    Http::fake(function () use (&$attempts, $key, $studentText) {
        $attempts++;

        throw new ConnectionException("Connection failure: {$key} {$studentText}");
    });

    $exception = captureDifyException(
        fn () => app(DifyClient::class)->runTriage($studentText, '{}', 'student'),
    );

    expect($exception)->toBeInstanceOf(Unreachable::class)
        ->and($exception->getMessage())->not->toContain($key)
        ->and($exception->getMessage())->not->toContain($studentText);

    expect($attempts)->toBe(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($key, $studentText): bool {
        $serialized = json_encode([$message, $context]);

        return $context['kind'] === 'unreachable'
            && $context['http_status'] === null
            && $context['endpoint'] === 'workflows/run'
            && array_key_exists('latency_ms', $context)
            && ! str_contains($serialized, $key)
            && ! str_contains($serialized, $studentText);
    });
});

test('retrieval connection errors are attempted twice and a gateway binding resolves to DifyClient', function (): void {
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;

        throw new ConnectionException('timeout');
    });

    expect(fn () => app(DifyGateway::class)->retrieve('query', 'it_support'))
        ->toThrow(Unreachable::class);

    expect($attempts)->toBe(2);
    expect(app(DifyGateway::class))->toBeInstanceOf(DifyClient::class);
});

test('workflow timeouts are unreachable and are not retried', function (): void {
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;

        throw new ConnectionException('timeout');
    });

    expect(fn () => app(DifyClient::class)->runAnswer('question', '[]', 'ar', 'student'))
        ->toThrow(Unreachable::class);

    expect($attempts)->toBe(1);
});

test('FakeDifyGateway returns configured DTOs and records the three interface calls', function (): void {
    $retrieval = new RetrievalResult([], 17);
    $triage = new WorkflowResult(['route' => 'network'], false, null, null, null, null, null, 18);
    $answer = new WorkflowResult(['answer' => 'help'], true, 'succeeded', 'run', null, 0.5, 10, 19);
    $fake = new FakeDifyGateway($retrieval, $triage, $answer);

    expect($fake->retrieve('query', 'it_support', 2))->toBe($retrieval)
        ->and($fake->runTriage('text', '{}', 'user'))->toBe($triage)
        ->and($fake->runAnswer('question', '[]', 'ar', 'user'))->toBe($answer)
        ->and($fake->calls)->toBe([
            ['method' => 'retrieve', 'arguments' => ['query', 'it_support', 2], 'timeout' => null],
            ['method' => 'runTriage', 'arguments' => ['text', '{}', 'user'], 'timeout' => null],
            ['method' => 'runAnswer', 'arguments' => ['question', '[]', 'ar', 'user'], 'timeout' => null],
        ]);
});

test('smoke command calls all workflows, captures raw bodies, and flags raw metadata whitespace', function (): void {
    $capturePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dify-smoke-'.Str::uuid();
    config(['dify.capture_path' => $capturePath]);

    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/retrieve')) {
            return Http::response([
                'records' => [[
                    'score' => 0.87,
                    'segment' => [
                        'content' => 'تأكد من تشغيل Wi-Fi.',
                        'document' => [
                            'id' => 'doc-wifi',
                            'name' => 'Wi-Fi',
                            'doc_metadata' => ['department_slug' => ' it_support '],
                        ],
                    ],
                ]],
            ]);
        }

        return Http::response(successfulWorkflowResponse('{"fallback":true,"route":"network"}'));
    });

    try {
        $exitCode = Artisan::call('dify:smoke');
        $output = Artisan::output();

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('WHITESPACE')
            ->and($output)->toContain('records=1')
            ->and($output)->toContain('fallback');

        Http::assertSentCount(5);
        $files = glob($capturePath.DIRECTORY_SEPARATOR.'*.json') ?: [];

        expect($files)->toHaveCount(5);

        foreach ($files as $file) {
            expect(file_get_contents($file))->toBeString();
        }
    } finally {
        foreach (glob($capturePath.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($capturePath)) {
            rmdir($capturePath);
        }
    }
});

test('smoke command returns nonzero on a service failure and never prints keys', function (): void {
    $capturePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dify-smoke-failure-'.Str::uuid();
    config(['dify.capture_path' => $capturePath]);
    Http::fake([
        '*' => Http::response(['message' => 'invalid key'], 401),
    ]);

    try {
        $exitCode = Artisan::call('dify:smoke', ['--only' => 'answer']);
        $output = Artisan::output();

        expect($exitCode)->toBe(1)
            ->and($output)->toContain('FAIL')
            ->and($output)->toContain('unauthorized')
            ->and($output)->not->toContain('answer-test-key')
            ->and(glob($capturePath.DIRECTORY_SEPARATOR.'*.json') ?: [])->toHaveCount(1);
    } finally {
        foreach (glob($capturePath.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($capturePath)) {
            rmdir($capturePath);
        }
    }
});

test('smoke command refuses production and rejects unsupported only values without requests', function (): void {
    Http::fake(['*' => Http::response(['records' => []])]);
    $this->app->detectEnvironment(fn (): string => 'production');

    expect(Artisan::call('dify:smoke'))->toBe(1)
        ->and(Artisan::output())->toContain('production');

    $this->app->detectEnvironment(fn (): string => 'testing');

    expect(Artisan::call('dify:smoke', ['--only' => 'invalid']))->toBe(1)
        ->and(Artisan::output())->toContain('retrieve, triage, or answer');

    Http::assertNothingSent();
});
