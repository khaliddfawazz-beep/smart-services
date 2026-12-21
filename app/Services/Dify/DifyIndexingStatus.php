<?php

namespace App\Services\Dify;

/**
 * @see https://docs.dify.ai/api-reference/documents/get-document-indexing-status
 */
readonly class DifyIndexingStatus
{
    /**
     * @param  list<array{id: string, indexing_status: string, error: string|null}>  $documents
     */
    public function __construct(
        public string $batchId,
        public array $documents,
    ) {}
}
