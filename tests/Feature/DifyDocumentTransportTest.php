<?php

use App\Services\Dify\DifyDocumentGateway;
use App\Services\Dify\DifyClient;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'dify.base_url' => 'https://dify.test/v1',
        'dify.knowledge_key' => 'knowledge-secret',
        'dify.dataset_id' => 'dataset-id',
        'dify.timeouts.connect' => 5,
        'dify.timeouts.document_write' => 15,
        'dify.timeouts.document_status' => 8,
        'dify.knowledge_document.separator' => '=====',
        'dify.knowledge_document.max_length' => 3000,
        'dify.knowledge_document.overlap' => 1,
    ]);
});

test('document gateway creates updates disables and reads batch indexing status with knowledge key', function (): void {
    Http::fakeSequence()
        ->push(['document' => ['id' => 'doc-id'], 'batch' => 'create-batch'])
        ->push(['document' => ['id' => 'doc-id'], 'batch' => 'update-batch'])
        ->push(['result' => 'success'])
        ->push([
            'data' => [['id' => 'doc-id', 'indexing_status' => 'completed', 'error' => null]],
        ]);

    $gateway = app(DifyDocumentGateway::class);
    $created = $gateway->createTextDocument('dept-it_support', 'Arabic content', [
        'mode' => 'custom',
        'rules' => [
            'pre_processing_rules' => [
                ['id' => 'remove_extra_spaces', 'enabled' => true],
                ['id' => 'remove_urls_emails', 'enabled' => false],
            ],
            'segmentation' => ['separator' => '=====', 'max_tokens' => 3000, 'chunk_overlap' => 1],
        ],
    ]);
    $updated = $gateway->updateTextDocument('doc-id', 'dept-it_support', 'Updated content', [
        'mode' => 'custom',
        'rules' => [
            'pre_processing_rules' => [
                ['id' => 'remove_extra_spaces', 'enabled' => true],
                ['id' => 'remove_urls_emails', 'enabled' => false],
            ],
            'segmentation' => ['separator' => '=====', 'max_tokens' => 3000, 'chunk_overlap' => 1],
        ],
    ]);
    $gateway->disableDocument('doc-id');
    $status = $gateway->indexingStatus('update-batch');

    Http::assertSent(fn (Request $request): bool => $request->url()
        === 'https://dify.test/v1/datasets/dataset-id/document/create-by-text'
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer knowledge-secret')
        && $request->data() === [
            'name' => 'dept-it_support',
            'text' => 'Arabic content',
            'indexing_technique' => 'high_quality',
            'process_rule' => [
                'mode' => 'custom',
                'rules' => [
                    'pre_processing_rules' => [
                        ['id' => 'remove_extra_spaces', 'enabled' => true],
                        ['id' => 'remove_urls_emails', 'enabled' => false],
                    ],
                    'segmentation' => [
                        'separator' => '=====',
                        'max_tokens' => 3000,
                        'chunk_overlap' => 1,
                    ],
                ],
            ],
        ]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/documents/doc-id/update-by-text')
        && $request->data() === [
            'name' => 'dept-it_support',
            'text' => 'Updated content',
            'process_rule' => [
                'mode' => 'custom',
                'rules' => [
                    'pre_processing_rules' => [
                        ['id' => 'remove_extra_spaces', 'enabled' => true],
                        ['id' => 'remove_urls_emails', 'enabled' => false],
                    ],
                    'segmentation' => [
                        'separator' => '=====',
                        'max_tokens' => 3000,
                        'chunk_overlap' => 1,
                    ],
                ],
            ],
        ]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/documents/status/disable')
        && $request->data() === ['document_ids' => ['doc-id']]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_ends_with($request->url(), '/documents/update-batch/indexing-status'));

    expect($created->documentId)->toBe('doc-id')
        ->and($created->batchId)->toBe('create-batch')
        ->and($updated->documentId)->toBe('doc-id')
        ->and($updated->batchId)->toBe('update-batch')
        ->and($status->documents[0]['indexing_status'])->toBe('completed')
        ->and(Http::recorded())->toHaveCount(4);
});

test('create 400 diagnostics include the Dify code and message without retrying', function (): void {
    Http::fake(['*' => Http::response([
        'code' => 'invalid_param',
        'message' => 'Indexing technique is required.',
    ], 400)]);

    try {
        app(DifyDocumentGateway::class)->createTextDocument('dept-it_support', 'PRIVATE ARTICLE TEXT', []);
        test()->fail('Expected a BadRequest exception.');
    } catch (DifyException $exception) {
        expect($exception->kind)->toBe(DifyExceptionKind::BadRequest)
            ->and($exception->getMessage())
            ->toContain('dify code=invalid_param message=Indexing technique is required.');
    }

    expect(Http::recorded())->toHaveCount(1);
});

test('Dify diagnostics redact keys and request text and cap messages at 200 characters', function (): void {
    $title = 'Private Article Title';
    $documentText = "[[A:42]] {$title}\nPRIVATE ARTICLE TEXT";
    $longMessage = 'app-SECRET123 dataset-SECRET456 Bearer fake-token '.$title.' '.$documentText
        .' '.str_repeat('long diagnostic ', 30);
    Http::fake(['*' => Http::response([
        'code' => 'invalid_param',
        'message' => $longMessage,
    ], 400)]);

    try {
        app(DifyDocumentGateway::class)->createTextDocument('dept-it_support', $documentText, []);
        test()->fail('Expected a Dify exception.');
    } catch (DifyException $exception) {
        $message = $exception->getMessage();
        $diagnostic = substr($message, strpos($message, ' message=') + strlen(' message='));

        expect($message)->not->toContain('app-SECRET123')
            ->and($message)->not->toContain('dataset-SECRET456')
            ->and($message)->not->toContain('Bearer fake-token')
            ->and($message)->not->toContain($documentText)
            ->and($message)->not->toContain($title)
            ->and(mb_strlen($diagnostic))->toBeLessThanOrEqual(200);
    }
});

test('non-json 500 errors disclose only the HTTP status', function (): void {
    Http::fake(['*' => Http::response('PRIVATE SERVER RESPONSE', 500)]);

    try {
        app(DifyDocumentGateway::class)->createTextDocument('dept-it_support', 'PRIVATE ARTICLE TEXT', []);
        test()->fail('Expected a ServerError exception.');
    } catch (DifyException $exception) {
        expect($exception->kind)->toBe(DifyExceptionKind::ServerError)
            ->and($exception->getMessage())->toContain('HTTP status=500')
            ->and($exception->getMessage())->not->toContain('PRIVATE SERVER RESPONSE')
            ->and($exception->getMessage())->not->toContain('PRIVATE ARTICLE TEXT');
    }

    expect(Http::recorded())->toHaveCount(1);
});

test('create and update failures are not retried and update keeps its existing payload', function (): void {
    Http::fake(['*' => Http::response([
        'code' => 'invalid_param',
        'message' => 'Rejected.',
    ], 400)]);
    $gateway = app(DifyDocumentGateway::class);
    $processRule = [
        'mode' => 'custom',
        'rules' => [
            'pre_processing_rules' => [
                ['id' => 'remove_extra_spaces', 'enabled' => true],
                ['id' => 'remove_urls_emails', 'enabled' => false],
            ],
            'segmentation' => [
                'separator' => '=====',
                'max_tokens' => 3000,
                'chunk_overlap' => 1,
            ],
        ],
    ];

    foreach ([
        fn () => $gateway->createTextDocument('dept-it_support', 'Create text', $processRule),
        fn () => $gateway->updateTextDocument('doc-id', 'dept-it_support', 'Update text', $processRule),
    ] as $write) {
        try {
            $write();
            test()->fail('Expected a Dify exception.');
        } catch (DifyException $exception) {
            expect($exception->kind)->toBe(DifyExceptionKind::BadRequest);
        }
    }

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_ends_with(
        $request->url(),
        '/documents/doc-id/update-by-text',
    ) && $request->data() === [
        'name' => 'dept-it_support',
        'text' => 'Update text',
        'process_rule' => $processRule,
    ]);
});
