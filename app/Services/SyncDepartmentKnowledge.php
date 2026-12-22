<?php

namespace App\Services;

use App\Enums\KnowledgeSyncStatus;
use App\Models\Department;
use App\Models\KnowledgeSyncDocument;
use App\Services\Dify\DifyDocumentGateway;
use App\Services\Dify\Exceptions\DifyException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @see https://laravel.com/docs/12.x/database#database-transactions
 * @see https://docs.dify.ai/api-reference/documents/create-document-by-text
 * @see https://docs.dify.ai/api-reference/documents/update-document-by-text
 */
class SyncDepartmentKnowledge
{
    public function __construct(
        private readonly KnowledgeArticleDocumentBuilder $documentBuilder,
        private readonly DifyDocumentGateway $gateway,
    ) {}

    public function sync(Department $department): KnowledgeSyncDocument
    {
        $startedAt = hrtime(true);
        $document = $this->documentBuilder->build($department);
        $state = $this->stateFor($department);

        if ($document->articleIds === []) {
            if ($state->dify_document_id !== null && $state->status !== KnowledgeSyncStatus::DISABLED->value) {
                try {
                    $this->gateway->disableDocument($state->dify_document_id);
                } catch (DifyException $exception) {
                    return $this->failed($department, $state, $exception, count($document->articleIds), $startedAt);
                }
            }

            $state = $this->store($state, [
                'status' => KnowledgeSyncStatus::DISABLED->value,
                'last_error' => null,
                'last_synced_at' => now(),
            ]);

            return $this->logSync($department, $state, 0, $startedAt);
        }

        if (
            $state->dify_document_id !== null
            && $state->last_hash === $document->hash
            && $state->status === KnowledgeSyncStatus::INDEXED->value
        ) {
            return $this->logSync($department, $state, count($document->articleIds), $startedAt);
        }

        try {
            $processRule = $this->processRule();
            $name = 'dept-'.trim($department->slug);
            $difyDocument = $state->dify_document_id === null
                ? $this->gateway->createTextDocument($name, $document->text, $processRule)
                : $this->gateway->updateTextDocument(
                    $state->dify_document_id,
                    $name,
                    $document->text,
                    $processRule,
                );
        } catch (DifyException $exception) {
            return $this->failed($department, $state, $exception, count($document->articleIds), $startedAt);
        }

        $state = $this->store($state, [
            'dify_document_id' => $state->dify_document_id ?? $difyDocument->documentId,
            'last_hash' => $document->hash,
            'last_batch_id' => $difyDocument->batchId,
            'status' => KnowledgeSyncStatus::INDEXING->value,
            'last_error' => null,
            'last_synced_at' => now(),
        ]);

        return $this->logSync($department, $state, count($document->articleIds), $startedAt);
    }

    /**
     * @return list<KnowledgeSyncDocument>
     */
    public function checkIndexingStatus(?Department $department = null): array
    {
        $query = KnowledgeSyncDocument::query()
            ->where('status', KnowledgeSyncStatus::INDEXING->value)
            ->whereNotNull('last_batch_id')
            ->with('department')
            ->orderBy('id');

        if ($department !== null) {
            $query->where('department_id', $department->id);
        }

        /** @var Collection<int, KnowledgeSyncDocument> $states */
        $states = $query->get();
        $checked = [];

        foreach ($states as $state) {
            $startedAt = hrtime(true);
            $owner = $state->department;

            if ($owner === null) {
                continue;
            }

            try {
                $indexingStatus = $this->gateway->indexingStatus((string) $state->last_batch_id);
            } catch (DifyException $exception) {
                $state = $this->store($state, [
                    'status' => KnowledgeSyncStatus::FAILED->value,
                    'last_error' => $this->safeError($exception),
                ]);
                $checked[] = $this->logSync($owner, $state, 0, $startedAt);

                continue;
            }

            $documentStatus = null;

            foreach ($indexingStatus->documents as $indexedDocument) {
                if ($indexedDocument['id'] === $state->dify_document_id) {
                    $documentStatus = $indexedDocument['indexing_status'];

                    break;
                }
            }

            if ($documentStatus === 'completed') {
                $state = $this->store($state, [
                    'status' => KnowledgeSyncStatus::INDEXED->value,
                    'last_error' => null,
                    'last_synced_at' => now(),
                ]);
            } elseif ($documentStatus === 'error') {
                $state = $this->store($state, [
                    'status' => KnowledgeSyncStatus::FAILED->value,
                    'last_error' => 'Dify indexing failed.',
                ]);
            } elseif ($documentStatus === null) {
                $state = $this->store($state, [
                    'status' => KnowledgeSyncStatus::FAILED->value,
                    'last_error' => 'Dify returned an invalid indexing status.',
                ]);
            }

            $checked[] = $this->logSync($owner, $state, 0, $startedAt);
        }

        return $checked;
    }

    /**
     * @return array{
     *     mode: string,
     *     rules: array{
     *         pre_processing_rules: list<array{id: string, enabled: bool}>,
     *         segmentation: array{separator: string, max_tokens: int, chunk_overlap: int}
     *     }
     * }
     */
    private function processRule(): array
    {
        return [
            'mode' => 'custom',
            'rules' => [
                'pre_processing_rules' => [
                    ['id' => 'remove_extra_spaces', 'enabled' => true],
                    ['id' => 'remove_urls_emails', 'enabled' => false],
                ],
                'segmentation' => [
                    'separator' => (string) config('dify.knowledge_document.separator', '====='),
                    'max_tokens' => (int) config('dify.knowledge_document.max_length', 3000),
                    'chunk_overlap' => (int) config('dify.knowledge_document.overlap', 1),
                ],
            ],
        ];
    }

    private function stateFor(Department $department): KnowledgeSyncDocument
    {
        return DB::transaction(function () use ($department): KnowledgeSyncDocument {
            $state = KnowledgeSyncDocument::query()
                ->where('department_id', $department->id)
                ->lockForUpdate()
                ->first();

            if ($state !== null) {
                return $state;
            }

            return KnowledgeSyncDocument::query()->create([
                'department_id' => $department->id,
                'status' => KnowledgeSyncStatus::PENDING->value,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(KnowledgeSyncDocument $state, array $attributes): KnowledgeSyncDocument
    {
        return DB::transaction(function () use ($state, $attributes): KnowledgeSyncDocument {
            $locked = KnowledgeSyncDocument::query()->lockForUpdate()->findOrFail($state->id);
            $locked->fill($attributes);
            $locked->save();

            return $locked;
        });
    }

    private function failed(
        Department $department,
        KnowledgeSyncDocument $state,
        DifyException $exception,
        int $articleCount,
        int $startedAt,
    ): KnowledgeSyncDocument {
        $state = $this->store($state, [
            'status' => KnowledgeSyncStatus::FAILED->value,
            'last_error' => $this->safeError($exception),
        ]);

        return $this->logSync($department, $state, $articleCount, $startedAt);
    }

    private function safeError(DifyException $exception): string
    {
        return 'Dify request failed ('.$exception->kind->value.').';
    }

    private function logSync(
        Department $department,
        KnowledgeSyncDocument $state,
        int $articleCount,
        int $startedAt,
    ): KnowledgeSyncDocument {
        Log::info('Department knowledge sync completed.', [
            'department_slug' => trim($department->slug),
            'document_id' => $state->dify_document_id,
            'batch_id' => $state->last_batch_id,
            'status' => $state->status,
            'article_count' => $articleCount,
            'latency_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
        ]);

        return $state;
    }
}
