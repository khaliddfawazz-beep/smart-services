<?php

namespace App\Services\Rag;

use App\Enums\RagReason;
use App\Enums\RagStatus;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\Exceptions\Unreachable;
use App\Services\Dify\RetrievedPassage;
use App\Services\KnowledgeArticleChunkParser;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * @see https://laravel.com/docs/12.x/eloquent#retrieving-models
 * @see https://laravel.com/docs/12.x/logging#writing-log-messages
 */
class RagService
{
    public function __construct(
        private readonly DifyGateway $gateway,
        private readonly KnowledgeArticleChunkParser $chunkParser,
    ) {}

    public function answer(RagInput $input, ?Closure $remainingSeconds = null): RagResult
    {
        if ($input->safetyRisk) {
            return $this->finish($this->result(
                RagStatus::SAFETY_BLOCKED,
                null,
                issues: ['safety_blocked'],
            ));
        }

        $departmentSlug = mb_strtolower(trim($input->departmentSlug), 'UTF-8');
        $department = $this->findDepartment($departmentSlug);

        if ($department === null) {
            return $this->finish($this->result(
                RagStatus::FAILED,
                RagReason::INVALID_DEPARTMENT,
                issues: [RagReason::INVALID_DEPARTMENT->value],
            ));
        }

        if (trim($input->question) === '') {
            throw new InvalidArgumentException('A question is required for RAG answering.');
        }

        $question = mb_substr(
            $input->question,
            0,
            max(0, (int) config('ai.rag.max_query_chars', 600)),
            'UTF-8',
        );
        $retrievalStartedAt = hrtime(true);

        try {
            $timeoutSeconds = $this->boundedTimeout(
                'dify.timeouts.retrieve',
                8,
                $remainingSeconds,
            );

            if ($timeoutSeconds !== null && $timeoutSeconds <= 0) {
                throw new Unreachable('datasets/{dataset_id}/retrieve', 0);
            }

            $retrieval = $this->gateway->retrieve(
                $question,
                $departmentSlug,
                max(0, (int) config('ai.rag.top_k', 4)),
                $timeoutSeconds,
            );
        } catch (DifyException $exception) {
            $latencyMs = $exception->latencyMs ?? $this->elapsedMs($retrievalStartedAt);

            return $this->finish($this->result(
                RagStatus::FAILED,
                RagReason::DIFY_ERROR,
                retrievalLatencyMs: $latencyMs,
                workflowRunId: $exception->workflowRunId,
                errorKind: $exception->kind,
                issues: [RagReason::DIFY_ERROR->value],
            ));
        }

        $stats = $this->emptyStats();
        $stats['retrieved'] = count($retrieval->passages);
        $issues = [];
        $validatedByArticleId = [];
        $minScore = (float) config('ai.rag.min_score', 0.60);

        foreach ($retrieval->passages as $index => $passage) {
            if (! $passage instanceof RetrievedPassage) {
                $stats['unknownMarker']++;
                $issues[] = 'unknown_marker';

                continue;
            }

            $metadataDepartmentSlug = $passage->metadata['department_slug'] ?? null;

            if (
                ! is_string($metadataDepartmentSlug)
                || mb_strtolower(trim($metadataDepartmentSlug), 'UTF-8') !== $departmentSlug
            ) {
                $stats['departmentMismatch']++;
                $issues[] = 'department_mismatch';

                continue;
            }

            $chunk = $this->chunkParser->parse($passage->content);

            if ($chunk === null) {
                $stats['unknownMarker']++;
                $issues[] = 'unknown_marker';

                continue;
            }

            if (! is_finite($passage->score) || $passage->score < $minScore) {
                $stats['belowThreshold']++;
                $issues[] = 'below_threshold';

                continue;
            }

            $article = KnowledgeArticle::query()
                ->whereKey($chunk->articleId)
                ->where('department_id', $department->id)
                ->where('is_published', true)
                ->first(['id', 'title']);

            if ($article === null) {
                $stats['stale']++;
                $issues[] = 'stale';

                continue;
            }

            $key = (string) $article->id;
            $candidate = [
                'articleId' => (int) $article->id,
                'title' => (string) $article->title,
                'score' => $passage->score,
                'text' => $chunk->body,
                'position' => $index,
            ];

            if (! isset($validatedByArticleId[$key]) || $passage->score > $validatedByArticleId[$key]['score']) {
                $validatedByArticleId[$key] = $candidate;
            }
        }

        $validatedPassages = array_values($validatedByArticleId);
        usort($validatedPassages, static function (array $left, array $right): int {
            if ($left['score'] === $right['score']) {
                return $left['position'] <=> $right['position'];
            }

            return $left['score'] > $right['score'] ? -1 : 1;
        });

        $selectedPassages = array_slice(
            $validatedPassages,
            0,
            max(0, (int) config('ai.rag.max_passages_to_answer', 3)),
        );
        $stats['usedForAnswer'] = count($selectedPassages);
        $stats['topScore'] = $selectedPassages[0]['score'] ?? null;

        if ($selectedPassages === []) {
            $onlyBelowThreshold = $stats['retrieved'] > 0
                && $stats['belowThreshold'] === $stats['retrieved'];
            $reason = $onlyBelowThreshold ? RagReason::BELOW_THRESHOLD : RagReason::NO_PASSAGES;

            return $this->finish($this->result(
                RagStatus::NO_ANSWER,
                $reason,
                stats: $stats,
                retrievalLatencyMs: $retrieval->latencyMs,
                issues: array_values(array_unique($issues ?: [$reason->value])),
            ));
        }

        $maxPassageChars = max(0, (int) config('ai.rag.max_passage_chars', 1500));
        $passagesForAnswer = array_map(
            static fn (array $passage): array => [
                'id' => (string) $passage['articleId'],
                'title' => $passage['title'],
                'text' => mb_substr($passage['text'], 0, $maxPassageChars, 'UTF-8'),
            ],
            $selectedPassages,
        );
        $passagesJson = json_encode(
            $passagesForAnswer,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
        $answerStartedAt = hrtime(true);

        try {
            $timeoutSeconds = $this->boundedTimeout(
                'dify.timeouts.answer_workflow',
                25,
                $remainingSeconds,
            );

            if ($timeoutSeconds !== null && $timeoutSeconds <= 0) {
                throw new Unreachable('workflows/run', 0);
            }

            $workflowResult = $this->gateway->runAnswer(
                $question,
                $passagesJson,
                $input->locale,
                'student-'.$input->studentId,
                $timeoutSeconds,
            );
        } catch (DifyException $exception) {
            $latencyMs = $exception->latencyMs ?? $this->elapsedMs($answerStartedAt);

            return $this->finish($this->result(
                RagStatus::FAILED,
                RagReason::DIFY_ERROR,
                stats: $stats,
                retrievalLatencyMs: $retrieval->latencyMs,
                answerLatencyMs: $latencyMs,
                workflowRunId: $exception->workflowRunId,
                errorKind: $exception->kind,
                issues: [RagReason::DIFY_ERROR->value],
            ));
        }

        if ($workflowResult->usedFallback) {
            return $this->finish($this->result(
                RagStatus::FAILED,
                RagReason::FALLBACK,
                stats: $stats,
                retrievalLatencyMs: $retrieval->latencyMs,
                answerLatencyMs: $workflowResult->latencyMs,
                workflowRunId: $workflowResult->workflowRunId,
                totalTokens: $workflowResult->totalTokens,
                issues: [RagReason::FALLBACK->value],
            ));
        }

        $output = $workflowResult->output;

        if (
            array_is_list($output)
            || ! array_key_exists('answerable', $output)
            || ! array_key_exists('steps', $output)
            || ! array_key_exists('used_passage_ids', $output)
        ) {
            return $this->finish($this->result(
                RagStatus::FAILED,
                RagReason::INVALID_OUTPUT,
                stats: $stats,
                retrievalLatencyMs: $retrieval->latencyMs,
                answerLatencyMs: $workflowResult->latencyMs,
                workflowRunId: $workflowResult->workflowRunId,
                totalTokens: $workflowResult->totalTokens,
                issues: [RagReason::INVALID_OUTPUT->value],
            ));
        }

        if ($output['answerable'] !== true) {
            return $this->finish($this->result(
                RagStatus::NO_ANSWER,
                RagReason::MODEL_DECLINED,
                stats: $stats,
                retrievalLatencyMs: $retrieval->latencyMs,
                answerLatencyMs: $workflowResult->latencyMs,
                workflowRunId: $workflowResult->workflowRunId,
                totalTokens: $workflowResult->totalTokens,
                issues: [RagReason::MODEL_DECLINED->value],
            ));
        }

        $steps = $this->validatedSteps($output['steps']);
        $sentPassagesById = [];

        foreach ($selectedPassages as $passage) {
            $sentPassagesById[(string) $passage['articleId']] = $passage;
        }

        $usedIds = $this->validatedUsedIds($output['used_passage_ids'], $sentPassagesById);

        if ($steps === [] || $usedIds === null) {
            return $this->finish($this->result(
                RagStatus::NO_ANSWER,
                RagReason::INVALID_CITATIONS,
                stats: $stats,
                retrievalLatencyMs: $retrieval->latencyMs,
                answerLatencyMs: $workflowResult->latencyMs,
                workflowRunId: $workflowResult->workflowRunId,
                totalTokens: $workflowResult->totalTokens,
                issues: [RagReason::INVALID_CITATIONS->value],
            ));
        }

        $sources = [];
        $seenSourceIds = [];

        foreach ($usedIds as $usedId) {
            if (isset($seenSourceIds[$usedId])) {
                continue;
            }

            $seenSourceIds[$usedId] = true;
            $passage = $sentPassagesById[$usedId];
            $sources[] = new RagSource(
                $passage['articleId'],
                $passage['title'],
                $passage['score'],
            );
        }

        return $this->finish($this->result(
            RagStatus::ANSWERED,
            null,
            $steps,
            $sources,
            $stats,
            $retrieval->latencyMs,
            $workflowResult->latencyMs,
            $workflowResult->workflowRunId,
            $workflowResult->totalTokens,
            issues: array_values(array_unique($issues)),
        ));
    }

    private function findDepartment(string $slug): ?Department
    {
        if ($slug === '') {
            return null;
        }

        return Department::query()
            ->orderBy('id')
            ->get(['id', 'slug'])
            ->first(fn (Department $department): bool => mb_strtolower(trim($department->slug), 'UTF-8') === $slug);
    }

    /**
     * @return list<string>
     */
    private function validatedSteps(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        $maxSteps = max(0, (int) config('ai.rag.max_steps', 8));
        $maxStepChars = max(0, (int) config('ai.rag.max_step_chars', 400));

        if ($maxSteps === 0 || $maxStepChars === 0) {
            return [];
        }

        $steps = [];

        foreach ($value as $step) {
            if (! is_string($step)) {
                continue;
            }

            $step = trim($step);

            if ($step === '') {
                continue;
            }

            $step = trim(mb_substr($step, 0, $maxStepChars, 'UTF-8'));

            if ($step === '') {
                continue;
            }

            $steps[] = $step;

            if (count($steps) >= $maxSteps) {
                break;
            }
        }

        return $steps;
    }

    /**
     * @param  array<string, array{articleId: int, title: string, score: float, text: string, position: int}>  $sentPassagesById
     * @return list<string>|null
     */
    private function validatedUsedIds(mixed $value, array $sentPassagesById): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            return null;
        }

        foreach ($value as $id) {
            if (! is_string($id) || ! array_key_exists($id, $sentPassagesById)) {
                return null;
            }
        }

        return $value;
    }

    /**
     * @return array{
     *     retrieved: int,
     *     usedForAnswer: int,
     *     topScore: float|null,
     *     departmentMismatch: int,
     *     unknownMarker: int,
     *     belowThreshold: int,
     *     stale: int
     * }
     */
    private function emptyStats(): array
    {
        return [
            'retrieved' => 0,
            'usedForAnswer' => 0,
            'topScore' => null,
            'departmentMismatch' => 0,
            'unknownMarker' => 0,
            'belowThreshold' => 0,
            'stale' => 0,
        ];
    }

    /**
     * @param  list<string>  $steps
     * @param  list<RagSource>  $sources
     * @param  array{
     *     retrieved: int,
     *     usedForAnswer: int,
     *     topScore: float|null,
     *     departmentMismatch: int,
     *     unknownMarker: int,
     *     belowThreshold: int,
     *     stale: int
     * }|null  $stats
     * @param  list<string>  $issues
     */
    private function result(
        RagStatus $status,
        ?RagReason $reason,
        array $steps = [],
        array $sources = [],
        ?array $stats = null,
        ?int $retrievalLatencyMs = null,
        ?int $answerLatencyMs = null,
        ?string $workflowRunId = null,
        ?int $totalTokens = null,
        ?DifyExceptionKind $errorKind = null,
        array $issues = [],
    ): RagResult {
        return new RagResult(
            $status,
            $reason,
            $steps,
            $sources,
            $stats ?? $this->emptyStats(),
            $retrievalLatencyMs,
            $answerLatencyMs,
            $workflowRunId,
            $totalTokens,
            $errorKind,
            $issues,
        );
    }

    private function finish(RagResult $result): RagResult
    {
        Log::info('RAG answer completed.', [
            'status' => $result->status->value,
            'reason' => $result->reason?->value,
            'retrieval_latency_ms' => $result->retrievalLatencyMs,
            'answer_latency_ms' => $result->answerLatencyMs,
        ]);

        return $result;
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }

    private function boundedTimeout(string $configKey, float $default, ?Closure $remainingSeconds): ?float
    {
        if ($remainingSeconds === null) {
            return null;
        }

        return min(
            (float) config($configKey, $default),
            max(0.0, $remainingSeconds()),
        );
    }
}
