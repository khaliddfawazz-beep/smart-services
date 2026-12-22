<?php

namespace App\Services\Dify;

/**
 * @see https://docs.dify.ai/api-reference/documents/create-document-by-text
 * @see https://docs.dify.ai/api-reference/documents/update-document-by-text
 * @see https://docs.dify.ai/api-reference/documents/get-document-indexing-status
 * @see https://docs.dify.ai/api-reference/documents/update-document-status-in-batch
 */
interface DifyDocumentGateway
{
    /**
     * @param  array<string, mixed>  $processRule
     */
    public function createTextDocument(string $name, string $text, array $processRule): DifyDocumentResult;

    /**
     * @param  array<string, mixed>  $processRule
     */
    public function updateTextDocument(
        string $documentId,
        string $name,
        string $text,
        array $processRule,
    ): DifyDocumentResult;

    public function disableDocument(string $documentId): void;

    public function indexingStatus(string $batchId): DifyIndexingStatus;
}
