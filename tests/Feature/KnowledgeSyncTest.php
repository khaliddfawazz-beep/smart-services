<?php

use App\Jobs\SyncDepartmentKnowledgeJob;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeSyncDocument;
use App\Services\SyncDepartmentKnowledge;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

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

    $this->department = Department::factory()->create([
        'slug' => 'it_support',
        'description' => 'Department description',
    ]);
});

function knowledgeSyncArticle(Department $department, array $attributes = []): KnowledgeArticle
{
    return KnowledgeArticle::forceCreate(array_replace([
        'department_id' => $department->id,
        'title' => 'Database article title',
        'content' => 'Article body from database',
        'is_published' => true,
    ], $attributes));
}

function knowledgeCreateResponse(string $documentId = 'dify-document-id', string $batch = 'batch-id'): array
{
    return [
        'document' => ['id' => $documentId],
        'batch' => $batch,
    ];
}

test('create sync sends the exact custom process rule and stores Dify ids and hash', function (): void {
    $article = knowledgeSyncArticle($this->department);
    $document = app(\App\Services\KnowledgeArticleDocumentBuilder::class)->build($this->department);
    Http::fake(['*' => Http::response(knowledgeCreateResponse(), 200)]);
    $beforeArticles = KnowledgeArticle::query()->count();

    $state = app(SyncDepartmentKnowledge::class)->sync($this->department);

    Http::assertSent(function (Request $request) use ($document): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://dify.test/v1/datasets/dataset-id/document/create-by-text'
            && $request->hasHeader('Authorization', 'Bearer knowledge-secret')
            && $request->data() === [
                'name' => 'dept-it_support',
                'text' => $document->text,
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
            ];
    });

    expect($state->dify_document_id)->toBe('dify-document-id')
        ->and($state->last_batch_id)->toBe('batch-id')
        ->and($state->last_hash)->toBe($document->hash)
        ->and($state->status)->toBe('indexing')
        ->and($state->last_error)->toBeNull()
        ->and(KnowledgeArticle::query()->count())->toBe($beforeArticles);
});

test('changed content updates the existing document and an indexed unchanged hash does nothing', function (): void {
    $article = knowledgeSyncArticle($this->department);
    $state = KnowledgeSyncDocument::query()->create([
        'department_id' => $this->department->id,
        'dify_document_id' => 'existing-document',
        'last_hash' => 'old-hash',
        'status' => 'indexed',
    ]);
    Http::fake(['*' => Http::response(knowledgeCreateResponse('existing-document', 'update-batch'), 200)]);

    $updated = app(SyncDepartmentKnowledge::class)->sync($this->department);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://dify.test/v1/datasets/dataset-id/documents/existing-document/update-by-text'
        && $request->data()['text'] === app(\App\Services\KnowledgeArticleDocumentBuilder::class)->build($this->department)->text);
    expect($updated->last_batch_id)->toBe('update-batch')
        ->and($updated->status)->toBe('indexing')
        ->and($updated->last_hash)->not->toBe('old-hash');

    $updated->update([
        'last_hash' => app(\App\Services\KnowledgeArticleDocumentBuilder::class)->build($this->department)->hash,
        'status' => 'indexed',
    ]);
    Http::fake();

    $unchanged = app(SyncDepartmentKnowledge::class)->sync($this->department);

    Http::assertNothingSent();
    expect($unchanged->status)->toBe('indexed')
        ->and($state->refresh()->dify_document_id)->toBe('existing-document');
});

test('empty department disables its existing Dify document without deleting it', function (): void {
    KnowledgeSyncDocument::query()->create([
        'department_id' => $this->department->id,
        'dify_document_id' => 'existing-document',
        'last_hash' => 'old-hash',
        'status' => 'indexed',
    ]);
    Http::fake(['*' => Http::response(['result' => 'success'], 200)]);

    $state = app(SyncDepartmentKnowledge::class)->sync($this->department);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === 'https://dify.test/v1/datasets/dataset-id/documents/status/disable'
        && $request->data() === ['document_ids' => ['existing-document']]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
    expect($state->status)->toBe('disabled');
});

test('create failures are stored safely and the next attempt creates and persists the document', function (): void {
    knowledgeSyncArticle($this->department, [
        'title' => 'PRIVATE ARTICLE TITLE',
        'content' => 'PRIVATE ARTICLE CONTENT',
    ]);
    Http::fakeSequence()
        ->push(['message' => 'knowledge-secret PRIVATE ARTICLE CONTENT'], 500)
        ->push(knowledgeCreateResponse('retried-document', 'retry-batch'), 200);

    $service = app(SyncDepartmentKnowledge::class);
    $failed = $service->sync($this->department);

    expect($failed->status)->toBe('failed')
        ->and($failed->last_error)->not->toContain('knowledge-secret')
        ->and($failed->last_error)->not->toContain('PRIVATE ARTICLE CONTENT')
        ->and($failed->dify_document_id)->toBeNull();

    $retried = $service->sync($this->department);

    Http::assertSentCount(2);
    expect($retried->dify_document_id)->toBe('retried-document')
        ->and($retried->last_batch_id)->toBe('retry-batch')
        ->and($retried->status)->toBe('indexing');
});

test('a successful prior create is updated rather than duplicated on a later sync', function (): void {
    $article = knowledgeSyncArticle($this->department);
    Http::fake([
        '*' => Http::response(knowledgeCreateResponse('stable-document', 'stable-batch'), 200),
    ]);
    $service = app(SyncDepartmentKnowledge::class);
    $created = $service->sync($this->department);
    $created->update(['status' => 'indexed']);
    $article->update(['content' => 'Changed after successful indexing']);
    Http::fake(['*' => Http::response(knowledgeCreateResponse('stable-document', 'next-batch'), 200)]);

    $updated = $service->sync($this->department);

    Http::assertSent(fn (Request $request): bool => str_ends_with(
        $request->url(),
        '/documents/stable-document/update-by-text',
    ));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/document/create-by-text'));
    expect($updated->dify_document_id)->toBe('stable-document');
});

test('an indexing batch reported completed, error, or running updates only to the appropriate state', function (): void {
    $department = Department::factory()->create();
    $completed = KnowledgeSyncDocument::query()->create([
        'department_id' => $department->id,
        'dify_document_id' => 'completed-document',
        'last_batch_id' => 'completed-batch',
        'status' => 'indexing',
    ]);
    $failed = KnowledgeSyncDocument::query()->create([
        'department_id' => Department::factory()->create()->id,
        'dify_document_id' => 'failed-document',
        'last_batch_id' => 'failed-batch',
        'status' => 'indexing',
    ]);
    $running = KnowledgeSyncDocument::query()->create([
        'department_id' => Department::factory()->create()->id,
        'dify_document_id' => 'running-document',
        'last_batch_id' => 'running-batch',
        'status' => 'indexing',
    ]);
    Http::fake(function (Request $request) {
        $batch = basename(dirname($request->url()));

        return match ($batch) {
            'completed-batch' => Http::response([
                'data' => [['id' => 'completed-document', 'indexing_status' => 'completed', 'error' => null]],
            ]),
            'failed-batch' => Http::response([
                'data' => [['id' => 'failed-document', 'indexing_status' => 'error', 'error' => 'secret article text']],
            ]),
            default => Http::response([
                'data' => [['id' => 'running-document', 'indexing_status' => 'indexing', 'error' => null]],
            ]),
        };
    });

    Artisan::call('knowledge:sync', ['--check' => true]);

    expect($completed->refresh()->status)->toBe('indexed')
        ->and($failed->refresh()->status)->toBe('failed')
        ->and($failed->last_error)->not->toContain('secret article text')
        ->and($running->refresh()->status)->toBe('indexing');
});

test('publishing editing and deleting articles dispatch a unique queued job without calling Dify', function (): void {
    Queue::fake();
    Http::fake();

    $article = knowledgeSyncArticle($this->department, ['is_published' => false]);
    $article->update(['is_published' => true]);
    $article->update(['content' => 'Updated body']);

    Queue::assertPushed(SyncDepartmentKnowledgeJob::class, 1);
    Http::assertNothingSent();

    $article->delete();
    Queue::assertPushed(SyncDepartmentKnowledgeJob::class, 1);
});

test('sync logs omit article content titles and keys', function (): void {
    knowledgeSyncArticle($this->department, [
        'title' => 'PRIVATE TITLE',
        'content' => 'PRIVATE ARTICLE CONTENT',
    ]);
    \Illuminate\Support\Facades\Log::spy();
    Http::fake(['*' => Http::response([
        'code' => 'invalid_param',
        'message' => 'knowledge-secret PRIVATE ARTICLE CONTENT PRIVATE TITLE',
    ], 400)]);

    $state = app(SyncDepartmentKnowledge::class)->sync($this->department);

    expect($state->status)->toBe('failed');
    \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()->with(
        'Department knowledge sync completed.',
        Mockery::on(fn (array $context): bool => ! str_contains(json_encode($context), 'PRIVATE TITLE')
            && ! str_contains(json_encode($context), 'PRIVATE ARTICLE CONTENT')
            && ! str_contains(json_encode($context), 'knowledge-secret')),
    );
});

test('sync changes no knowledge article or request rows', function (): void {
    knowledgeSyncArticle($this->department);
    $articleCount = KnowledgeArticle::query()->count();
    $requestCount = \App\Models\ServiceRequest::query()->count();
    Http::fake(['*' => Http::response(knowledgeCreateResponse(), 200)]);

    app(SyncDepartmentKnowledge::class)->sync($this->department);

    expect(KnowledgeArticle::query()->count())->toBe($articleCount)
        ->and(\App\Models\ServiceRequest::query()->count())->toBe($requestCount);
});

test('sync state table has a unique department constraint', function (): void {
    $indexes = \Illuminate\Support\Facades\Schema::getIndexes('knowledge_sync_documents');

    expect(\Illuminate\Support\Facades\Schema::hasTable('knowledge_sync_documents'))->toBeTrue()
        ->and(collect($indexes)->contains(fn (array $index): bool => $index['unique'] === true
            && $index['columns'] === ['department_id']))->toBeTrue();
});
