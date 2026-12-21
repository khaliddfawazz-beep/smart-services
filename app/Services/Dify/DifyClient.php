<?php

namespace App\Services\Dify;

use App\Services\Dify\Exceptions\BadRequest;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\InvalidOutput;
use App\Services\Dify\Exceptions\NotConfigured;
use App\Services\Dify\Exceptions\RateLimited;
use App\Services\Dify\Exceptions\ServerError;
use App\Services\Dify\Exceptions\Unauthorized;
use App\Services\Dify\Exceptions\Unreachable;
use App\Services\Dify\Exceptions\WorkflowFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * @see https://laravel.com/docs/12.x/http-client
 */
class DifyClient implements DifyDocumentGateway, DifyGateway
{
    private ?string $lastRawResponseBody = null;

    public function retrieve(
        string $query,
        string $departmentSlug,
        int $topK = 3,
        ?float $timeoutSeconds = null,
    ): RetrievalResult {
        $endpoint = 'datasets/{dataset_id}/retrieve';
        $startedAt = hrtime(true);
        $this->lastRawResponseBody = null;

        return $this->withFailureLogging($endpoint, function () use (
            $query,
            $departmentSlug,
            $topK,
            $timeoutSeconds,
            $endpoint,
            $startedAt,
        ): RetrievalResult {
            $slug = trim($departmentSlug);

            if ($slug === '') {
                throw new \InvalidArgumentException('The department slug must not be empty.');
            }

            $baseUrl = $this->requiredString('dify.base_url', $endpoint, $startedAt);
            $knowledgeKey = $this->requiredString('dify.knowledge_key', $endpoint, $startedAt);
            $datasetId = $this->requiredString('dify.dataset_id', $endpoint, $startedAt);
            $url = rtrim($baseUrl, '/').'/datasets/'.rawurlencode($datasetId).'/retrieve';
            $sensitive = [$query];

            $response = $this->send(
                $url,
                $endpoint,
                $knowledgeKey,
                [
                    'query' => $query,
                    'retrieval_model' => [
                        'search_method' => 'semantic_search',
                        'reranking_enable' => false,
                        'top_k' => $topK,
                        'score_threshold_enabled' => false,
                        'metadata_filtering_conditions' => [
                            'logical_operator' => 'and',
                            'conditions' => [[
                                'name' => 'department_slug',
                                'comparison_operator' => 'is',
                                'value' => $slug,
                            ]],
                        ],
                    ],
                ],
                $timeoutSeconds ?? (float) config('dify.timeouts.retrieve', 8),
                $startedAt,
                $timeoutSeconds === null,
                $sensitive,
            );

            $payload = $this->decodeResponseObject($response, $endpoint, $startedAt);

            if (! array_key_exists('records', $payload) || ! is_array($payload['records']) || ! array_is_list($payload['records'])) {
                throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
            }

            $passages = [];

            foreach ($payload['records'] as $record) {
                $segment = is_array($record) ? ($record['segment'] ?? null) : null;

                if (! is_array($record)
                    || ! is_numeric($record['score'] ?? null)
                    || ! is_array($segment)
                    || ! is_string($segment['content'] ?? null)) {
                    throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
                }

                $document = is_array($segment['document'] ?? null) ? $segment['document'] : [];

                $passages[] = new RetrievedPassage(
                    (float) $record['score'],
                    $segment['content'],
                    $this->optionalString($document['id'] ?? null),
                    $this->optionalString($document['name'] ?? null),
                    $this->normalizeMetadata($document['doc_metadata'] ?? []),
                );
            }

            return new RetrievalResult($passages, $this->latencyMs($startedAt));
        });
    }

    public function runTriage(
        string $studentText,
        string $catalogJson,
        string $user,
        ?float $timeoutSeconds = null,
    ): WorkflowResult {
        return $this->runWorkflow(
            [
                'student_text' => $studentText,
                'department_catalog' => $catalogJson,
            ],
            $user,
            'dify.triage_app_key',
            'triage_workflow',
            'workflows/run',
            [$studentText, $catalogJson, $user],
            $timeoutSeconds,
        );
    }

    public function runAnswer(
        string $question,
        string $passagesJson,
        string $locale,
        string $user,
        ?float $timeoutSeconds = null,
    ): WorkflowResult {
        return $this->runWorkflow(
            [
                'question' => $question,
                'passages' => $passagesJson,
                'locale' => $locale,
            ],
            $user,
            'dify.answer_app_key',
            'answer_workflow',
            'workflows/run',
            [$question, $passagesJson, $locale, $user],
            $timeoutSeconds,
        );
    }

    public function createTextDocument(string $name, string $text, array $processRule): DifyDocumentResult
    {
        $endpoint = 'datasets/{dataset_id}/document/create-by-text';
        $startedAt = hrtime(true);
        $this->lastRawResponseBody = null;
        $datasetId = $this->requiredString('dify.dataset_id', $endpoint, $startedAt);
        $knowledgeKey = $this->requiredString('dify.knowledge_key', $endpoint, $startedAt);
        $response = $this->send(
            rtrim($this->requiredString('dify.base_url', $endpoint, $startedAt), '/')
                .'/datasets/'.rawurlencode($datasetId).'/document/create-by-text',
            $endpoint,
            $knowledgeKey,
            [
                'name' => $name,
                'text' => $text,
                'indexing_technique' => 'high_quality',
                'process_rule' => $processRule,
            ],
            (int) config('dify.timeouts.document_write', 15),
            $startedAt,
            false,
            $this->documentSensitiveValues($name, $text),
        );

        return $this->documentResult($response, $endpoint, $startedAt);
    }

    public function updateTextDocument(
        string $documentId,
        string $name,
        string $text,
        array $processRule,
    ): DifyDocumentResult {
        $endpoint = 'datasets/{dataset_id}/documents/{document_id}/update-by-text';
        $startedAt = hrtime(true);
        $this->lastRawResponseBody = null;
        $datasetId = $this->requiredString('dify.dataset_id', $endpoint, $startedAt);
        $knowledgeKey = $this->requiredString('dify.knowledge_key', $endpoint, $startedAt);
        $response = $this->send(
            rtrim($this->requiredString('dify.base_url', $endpoint, $startedAt), '/')
                .'/datasets/'.rawurlencode($datasetId).'/documents/'.rawurlencode($documentId).'/update-by-text',
            $endpoint,
            $knowledgeKey,
            [
                'name' => $name,
                'text' => $text,
                'process_rule' => $processRule,
            ],
            (int) config('dify.timeouts.document_write', 15),
            $startedAt,
            false,
            [$documentId, ...$this->documentSensitiveValues($name, $text)],
        );

        return $this->documentResult($response, $endpoint, $startedAt);
    }

    public function disableDocument(string $documentId): void
    {
        $endpoint = 'datasets/{dataset_id}/documents/status/disable';
        $startedAt = hrtime(true);
        $this->lastRawResponseBody = null;
        $datasetId = $this->requiredString('dify.dataset_id', $endpoint, $startedAt);
        $knowledgeKey = $this->requiredString('dify.knowledge_key', $endpoint, $startedAt);

        $this->send(
            rtrim($this->requiredString('dify.base_url', $endpoint, $startedAt), '/')
                .'/datasets/'.rawurlencode($datasetId).'/documents/status/disable',
            $endpoint,
            $knowledgeKey,
            ['document_ids' => [$documentId]],
            (int) config('dify.timeouts.document_write', 15),
            $startedAt,
            false,
            [$documentId],
            'PATCH',
        );
    }

    public function indexingStatus(string $batchId): DifyIndexingStatus
    {
        $endpoint = 'datasets/{dataset_id}/documents/{batch}/indexing-status';
        $startedAt = hrtime(true);
        $this->lastRawResponseBody = null;
        $datasetId = $this->requiredString('dify.dataset_id', $endpoint, $startedAt);
        $knowledgeKey = $this->requiredString('dify.knowledge_key', $endpoint, $startedAt);
        $response = $this->send(
            rtrim($this->requiredString('dify.base_url', $endpoint, $startedAt), '/')
                .'/datasets/'.rawurlencode($datasetId).'/documents/'.rawurlencode($batchId).'/indexing-status',
            $endpoint,
            $knowledgeKey,
            [],
            (int) config('dify.timeouts.document_status', 8),
            $startedAt,
            false,
            [$batchId],
            'GET',
        );
        $payload = $this->decodeResponseObject($response, $endpoint, $startedAt);
        $documents = $payload['data'] ?? null;

        if (
            ! is_array($documents)
            || ! array_is_list($documents)
        ) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
        }

        $normalizedDocuments = [];

        foreach ($documents as $document) {
            if (
                ! is_array($document)
                || ! is_string($document['id'] ?? null)
                || ! is_string($document['indexing_status'] ?? null)
                || (isset($document['error']) && ! is_string($document['error']))
            ) {
                throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
            }

            $normalizedDocuments[] = [
                'id' => $document['id'],
                'indexing_status' => $document['indexing_status'],
                'error' => $document['error'] ?? null,
            ];
        }

        return new DifyIndexingStatus($batchId, $normalizedDocuments);
    }

    private function documentResult(Response $response, string $endpoint, int $startedAt): DifyDocumentResult
    {
        $payload = $this->decodeResponseObject($response, $endpoint, $startedAt);
        $document = $payload['document'] ?? null;

        if (! is_array($document) || ! is_string($document['id'] ?? null) || ! is_string($payload['batch'] ?? null)) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
        }

        return new DifyDocumentResult($document['id'], $payload['batch']);
    }

    public function takeLastRawResponseBody(): ?string
    {
        $body = $this->lastRawResponseBody;
        $this->lastRawResponseBody = null;

        return $body;
    }

    /**
     * @param  array<string, string>  $inputs
     * @param  list<string>  $sensitive
     */
    private function runWorkflow(
        array $inputs,
        string $user,
        string $keyConfig,
        string $timeoutConfig,
        string $endpoint,
        array $sensitive,
        ?float $timeoutSeconds = null,
    ): WorkflowResult {
        $startedAt = hrtime(true);
        $this->lastRawResponseBody = null;

        return $this->withFailureLogging($endpoint, function () use (
            $inputs,
            $user,
            $keyConfig,
            $timeoutConfig,
            $endpoint,
            $sensitive,
            $timeoutSeconds,
            $startedAt,
        ): WorkflowResult {
            $baseUrl = $this->requiredString('dify.base_url', $endpoint, $startedAt);
            $appKey = $this->requiredString($keyConfig, $endpoint, $startedAt);

            $response = $this->send(
                rtrim($baseUrl, '/').'/workflows/run',
                $endpoint,
                $appKey,
                [
                    'inputs' => $inputs,
                    'response_mode' => 'blocking',
                    'user' => $user,
                ],
                $timeoutSeconds ?? (float) config('dify.timeouts.'.$timeoutConfig, 12),
                $startedAt,
                false,
                $sensitive,
            );

            $payload = $this->decodeResponseObject($response, $endpoint, $startedAt);
            $data = $payload['data'] ?? null;

            if (! is_array($data)) {
                throw new InvalidOutput(
                    $endpoint,
                    $this->latencyMs($startedAt),
                    $response->status(),
                );
            }

            $workflowRunId = $this->optionalString($payload['workflow_run_id'] ?? $data['workflow_run_id'] ?? null);
            $taskId = $this->optionalString($payload['task_id'] ?? $data['task_id'] ?? null);
            $status = is_string($data['status'] ?? null) ? $data['status'] : null;

            if (array_key_exists('status', $data) && $data['status'] !== 'succeeded') {
                throw new WorkflowFailed(
                    $this->sanitizeServiceMessage($data['error'] ?? null, $sensitive),
                    $endpoint,
                    $this->latencyMs($startedAt),
                    $status,
                    $response->status(),
                    $workflowRunId,
                    $taskId,
                );
            }

            $outputs = is_array($data['outputs'] ?? null) ? $data['outputs'] : [];
            $result = $outputs['result'] ?? null;

            if (! is_string($result)) {
                throw new InvalidOutput(
                    $endpoint,
                    $this->latencyMs($startedAt),
                    $response->status(),
                    $workflowRunId,
                    $taskId,
                );
            }

            $output = $this->decodeWorkflowOutput(
                $result,
                $endpoint,
                $startedAt,
                $response->status(),
                $workflowRunId,
                $taskId,
            );

            return new WorkflowResult(
                $output,
                ($output['fallback'] ?? false) === true,
                $status,
                $workflowRunId,
                $taskId,
                is_numeric($data['elapsed_time'] ?? null) ? (float) $data['elapsed_time'] : null,
                is_numeric($data['total_tokens'] ?? null) ? (int) $data['total_tokens'] : null,
                $this->latencyMs($startedAt),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $sensitive
     */
    private function send(
        string $url,
        string $endpoint,
        string $token,
        array $body,
        float $timeout,
        int $startedAt,
        bool $retry,
        array $sensitive,
        string $method = 'POST',
    ): Response {
        try {
            $request = Http::acceptJson()
                ->withToken($token)
                ->connectTimeout((int) config('dify.timeouts.connect', 5))
                ->timeout($timeout);

            if ($retry) {
                $request->retry(
                    2,
                    300,
                    fn (Throwable $exception): bool => $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError()),
                    throw: false,
                );
            }

            $response = match ($method) {
                'GET' => $request->get($url),
                'PATCH' => $request->patch($url, $body),
                default => $request->post($url, $body),
            };
            $this->lastRawResponseBody = $response->body();
        } catch (ConnectionException) {
            throw new Unreachable($endpoint, $this->latencyMs($startedAt));
        }

        if ($response->successful()) {
            return $response;
        }

        $status = $response->status();
        $latencyMs = $this->latencyMs($startedAt);
        $errorDetails = $this->difyErrorDetails($response, $status, [
            ...$sensitive,
            $token,
        ]);

        if ($status === 401 || $status === 403) {
            throw new Unauthorized($status, $endpoint, $latencyMs, $errorDetails);
        }

        if ($status === 429) {
            throw new RateLimited(
                $status,
                $endpoint,
                $latencyMs,
                $this->retryAfterSeconds($response->header('Retry-After')),
                $errorDetails,
            );
        }

        if ($status >= 500) {
            throw new ServerError($status, $endpoint, $latencyMs, $errorDetails);
        }

        if ($status >= 400) {
            throw new BadRequest(
                'Dify returned a bad request: '.$errorDetails,
                $status,
                $endpoint,
                $latencyMs,
            );
        }

        throw new InvalidOutput($endpoint, $latencyMs, $status);
    }

    /**
     * @param  list<string>  $sensitive
     */
    private function difyErrorDetails(Response $response, int $status, array $sensitive): string
    {
        $payload = $response->json();

        if (! is_array($payload) || array_is_list($payload)) {
            return 'HTTP status='.$status;
        }

        $details = [];

        foreach (['code', 'message'] as $field) {
            $value = $payload[$field] ?? null;

            if ((! is_string($value) && ! is_numeric($value)) || trim((string) $value) === '') {
                continue;
            }

            $details[] = $field.'='.$this->sanitizeServiceMessage((string) $value, $sensitive);
        }

        return $details === []
            ? 'HTTP status='.$status
            : 'dify '.implode(' ', $details);
    }

    /**
     * @return list<string>
     */
    private function documentSensitiveValues(string $name, string $text): array
    {
        $sensitive = [$name, $text];
        $lines = preg_split('/\R/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($lines === false ? [] : $lines as $line) {
            $sensitive[] = trim($line);

            if (preg_match('/^\[\[A:[^\]]+\]\]\s*(.+)$/u', trim($line), $matches) === 1) {
                $sensitive[] = $matches[1];
            }
        }

        return array_values(array_unique(array_filter($sensitive, static fn (string $value): bool => $value !== '')));
    }

    private function decodeResponseObject(Response $response, string $endpoint, int $startedAt): array
    {
        $body = ltrim($response->body());

        if (! str_starts_with($body, '{')) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
        }

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
        }

        if (! is_array($payload)) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $response->status());
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeWorkflowOutput(
        string $result,
        string $endpoint,
        int $startedAt,
        int $httpStatus,
        ?string $workflowRunId,
        ?string $taskId,
    ): array {
        $result = trim($result);

        if (preg_match('/\A```[^\r\n]*\R(.*?)\R```[ \t]*\z/s', $result, $matches) === 1) {
            $result = trim($matches[1]);
        }

        if (! str_starts_with($result, '{')) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $httpStatus, $workflowRunId, $taskId);
        }

        try {
            $output = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $httpStatus, $workflowRunId, $taskId);
        }

        if (! is_array($output)) {
            throw new InvalidOutput($endpoint, $this->latencyMs($startedAt), $httpStatus, $workflowRunId, $taskId);
        }

        return $output;
    }

    /**
     * @return array<string, string>
     */
    private function normalizeMetadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            return [];
        }

        $normalized = [];

        if (array_is_list($metadata)) {
            foreach ($metadata as $item) {
                if (! is_array($item) || ! is_string($item['name'] ?? null)) {
                    continue;
                }

                $value = $this->metadataString($item['value'] ?? null);

                if ($value !== null) {
                    $normalized[trim($item['name'])] = $value;
                }
            }

            return $normalized;
        }

        foreach ($metadata as $name => $rawValue) {
            $value = $this->metadataString($rawValue);

            if ($value !== null) {
                $normalized[trim((string) $name)] = $value;
            }
        }

        return $normalized;
    }

    private function metadataString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
            return null;
        }

        return trim((string) $value);
    }

    /**
     * @param  list<string>  $sensitive
     */
    private function sanitizeServiceMessage(mixed $message, array $sensitive): string
    {
        if (! is_string($message)) {
            return 'Dify rejected the request.';
        }

        foreach ([
            (string) config('dify.triage_app_key', ''),
            (string) config('dify.answer_app_key', ''),
            (string) config('dify.knowledge_key', ''),
            ...$sensitive,
        ] as $value) {
            if ($value === '') {
                continue;
            }

            $normalized = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

            foreach (array_unique([
                $value,
                rawurlencode($value),
                urlencode($value),
                $normalized,
            ]) as $variant) {
                $message = str_replace($variant, '[redacted]', $message);
            }
        }

        $message = preg_replace('/\b(?:app|dataset)-[A-Z0-9_-]+/i', '[redacted]', $message) ?? '';
        $message = preg_replace('/\bBearer\b(?:\s+\S+)?/i', '[redacted]', $message) ?? '';
        $message = preg_replace('/[\x00-\x1F\x7F]/', ' ', $message) ?? '';
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');

        if ($message === '') {
            return 'Dify rejected the request.';
        }

        return mb_substr($message, 0, 200);
    }

    private function requiredString(string $configKey, string $endpoint, int $startedAt): string
    {
        $value = config($configKey);

        if (! is_string($value) || trim($value) === '') {
            throw new NotConfigured($configKey, $endpoint, $this->latencyMs($startedAt));
        }

        return trim($value);
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) || is_numeric($value) ? (string) $value : null;
    }

    private function retryAfterSeconds(?string $value): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    private function latencyMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }

    private function withFailureLogging(string $endpoint, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DifyException $exception) {
            Log::warning('Dify request failed.', [
                'kind' => $exception->kind->value,
                'http_status' => $exception->status,
                'endpoint' => $exception->endpoint ?? $endpoint,
                'latency_ms' => $exception->latencyMs,
                'workflow_run_id' => $exception->workflowRunId,
                'task_id' => $exception->taskId,
            ]);

            throw $exception;
        }
    }
}
