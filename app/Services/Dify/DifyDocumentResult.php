<?php

namespace App\Services\Dify;

/**
 * @see https://docs.dify.ai/api-reference/documents/create-document-by-text
 */
readonly class DifyDocumentResult
{
    public function __construct(
        public string $documentId,
        public string $batchId,
    ) {}
}
