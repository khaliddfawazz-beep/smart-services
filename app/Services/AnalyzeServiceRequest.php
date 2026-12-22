<?php

namespace App\Services;

use App\Enums\RagStatus;
use App\Enums\TriageStatus;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\DepartmentResource;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Services\Rag\RagInput;
use App\Services\Rag\RagResult;
use App\Services\Rag\RagService;
use App\Services\Triage\SafetyKeywordDetector;
use App\Services\Triage\TriageInput;
use App\Services\Triage\TriageResult;
use App\Services\Triage\TriageService;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @see https://laravel.com/docs/12.x/eloquent
 * @see https://laravel.com/docs/12.x/logging#writing-log-messages
 */
class AnalyzeServiceRequest
{
    private readonly Closure $clock;

    public function __construct(
        private readonly TriageService $triageService,
        private readonly RagService $ragService,
        private readonly SafetyKeywordDetector $safetyKeywordDetector,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
    }

    /**
     * @param  array{title: string, description: string, location?: string|null, department_id?: int|string|null}  $data
     * @return array{
     *     id: int,
     *     status: string,
     *     mode: string,
     *     safety_risk: bool,
     *     needs_manual_department: bool,
     *     suggestion: array{
     *         department: array<string, mixed>|null,
     *         category: array<string, mixed>|null,
     *         type: string|null,
     *         priority: string|null,
     *         summary: string|null
     *     },
     *     solution: array{status: string, steps: list<string>, sources: list<array{article_id: int, title: string}>}
     * }
     */
    public function analyze(array $data, int $studentId, string $locale): array
    {
        $startedAt = ($this->clock)();
        $deadline = $startedAt + max(0.0, (float) config('ai.analyze.max_total_seconds', 30));
        $remainingSeconds = fn (): float => max(0.0, $deadline - ($this->clock)());
        $mode = isset($data['department_id']) ? 'manual' : 'auto';
        $inputText = $data['title']."\n".$data['description'];

        if (($data['location'] ?? null) !== null) {
            $inputText .= "\n".$data['location'];
        }

        $precheckTerms = [];
        $safetyRisk = false;
        $needsManualDepartment = $mode === 'auto';
        $status = 'success';
        $ragStatus = null;
        $ragReason = null;
        $triageResult = null;
        $triageMs = null;
        $ragResult = null;
        $errorMessage = null;
        $exceptionClass = null;
        $department = null;
        $category = null;
        $type = null;
        $priority = null;
        $summary = null;
        $solution = [
            'status' => 'unavailable',
            'steps' => [],
            'sources' => [],
        ];

        try {
            $input = new TriageInput(
                $data['title'],
                $data['description'],
                $data['location'] ?? null,
            );
            $inputText = $input->studentText();
            $safetyText = $data['title']."\n".$data['description'];

            if (($data['location'] ?? null) !== null) {
                $safetyText .= "\n".$data['location'];
            }

            $precheckTerms = $this->safetyKeywordDetector->detect($safetyText);
            $safetyRisk = $precheckTerms !== [];

            if ($mode === 'manual') {
                $department = Department::query()->findOrFail((int) $data['department_id']);
                $needsManualDepartment = false;

                if ($safetyRisk) {
                    $solution['status'] = 'safety_blocked';
                    $ragStatus = RagStatus::SAFETY_BLOCKED->value;
                } else {
                    [$ragResult, $status, $ragStatus, $ragReason, $solution] = $this->answerWithRag(
                        $remainingSeconds,
                        $data,
                        $department,
                        $locale,
                        $studentId,
                        null,
                    );
                    $errorMessage = $status === 'unavailable' ? $ragReason : null;
                }
            } else {
                $triageStartedAt = ($this->clock)();

                try {
                    $triageResult = $this->triageService->analyze(
                        $input,
                        $studentId,
                        $remainingSeconds,
                    );
                } finally {
                    $triageMs = $this->elapsedMs($triageStartedAt);
                }

                $safetyRisk = $safetyRisk || $triageResult->safetyRisk;

                if ($triageResult->status !== TriageStatus::SUCCESS) {
                    $status = 'unavailable';
                    $needsManualDepartment = true;
                    $errorMessage = $triageResult->errorKind?->value ?? $triageResult->status->value;
                } else {
                    $department = $this->departmentForTriage($triageResult);
                    $category = $this->categoryForTriage($department, $triageResult);
                    $type = $triageResult->type?->value;
                    $priority = $triageResult->priority?->value;
                    $summary = $triageResult->summary;
                    $needsManualDepartment = $department === null || $triageResult->needsManualReview;

                    if ($safetyRisk) {
                        $solution['status'] = 'safety_blocked';
                        $ragStatus = RagStatus::SAFETY_BLOCKED->value;
                    } elseif (! $needsManualDepartment) {
                        [$ragResult, $status, $ragStatus, $ragReason, $solution] = $this->answerWithRag(
                            $remainingSeconds,
                            $data,
                            $department,
                            $locale,
                            $studentId,
                            $triageResult,
                        );
                        $errorMessage = $status === 'unavailable' ? $ragReason : null;
                    }
                }
            }
        } catch (Throwable $exception) {
            $status = 'unavailable';
            $exceptionClass = $exception::class;
            $errorMessage = $exceptionClass;
            $safetyRisk = $safetyRisk || $precheckTerms !== [];
            $solution = [
                'status' => 'unavailable',
                'steps' => [],
                'sources' => [],
            ];
        }

        if ($safetyRisk) {
            $solution = [
                'status' => 'safety_blocked',
                'steps' => [],
                'sources' => [],
            ];
            $ragStatus = RagStatus::SAFETY_BLOCKED->value;
        }

        $retrieveMs = $ragResult?->retrievalLatencyMs;
        $answerMs = $ragResult?->answerLatencyMs;
        $totalMs = $this->elapsedMs($startedAt);
        $totalTokens = $this->totalTokens($triageResult, $ragResult);
        $aiResult = AiResult::query()->create([
            'student_id' => $studentId,
            'input_text' => $inputText,
            'parsed_data' => [
                'mode' => $mode,
                'triage_status' => $triageResult?->status->value,
                'triage_issues' => $triageResult?->issues ?? [],
                'rag_stats' => $this->ragStats($ragResult),
                'rag_reason' => $ragReason,
                'matched_safety_terms_count' => count($precheckTerms),
                'total_tokens' => $totalTokens,
                'triage_ms' => $triageMs,
                'retrieve_ms' => $retrieveMs,
                'answer_ms' => $answerMs,
                'total_ms' => $totalMs,
            ],
            'raw_response' => $triageResult?->rawOutput,
            'model' => null,
            'prompt_version' => (string) config('ai.prompt_version', 'v1'),
            'status' => $status === 'success' ? 'success' : 'failed',
            'error_message' => $errorMessage,
            'latency_ms' => $totalMs,
            'tokens_input' => null,
            'tokens_output' => null,
            'suggested_type' => $type,
            'suggested_priority' => $priority,
            'suggested_category_id' => $category?->id,
            'suggested_department_id' => $department?->id,
            'summary' => $summary,
            'confidence' => null,
            'rag_status' => $ragStatus,
            'rag_answer' => $solution['status'] === 'answered' ? implode("\n", $solution['steps']) : null,
            'rag_sources' => $this->ragSources($ragResult),
            'safety_risk' => $safetyRisk,
            'needs_manual_department' => $needsManualDepartment,
            'mode' => $mode,
            'outcome' => null,
        ]);

        $context = [
            'analysis_id' => $aiResult->id,
            'status' => $status,
            'mode' => $mode,
            'rag_status' => $ragStatus,
            'rag_reason' => $ragReason,
            'latency_ms' => $aiResult->latency_ms,
            'triage_latency_ms' => $triageResult?->latencyMs,
            'rag_retrieval_latency_ms' => $ragResult?->retrievalLatencyMs,
            'rag_answer_latency_ms' => $ragResult?->answerLatencyMs,
            'triage_ms' => $triageMs,
            'retrieve_ms' => $retrieveMs,
            'answer_ms' => $answerMs,
            'total_ms' => $totalMs,
            ...($exceptionClass === null ? [] : ['exception_class' => $exceptionClass]),
        ];

        if ($exceptionClass === null) {
            Log::info('Request analysis completed.', $context);
        } else {
            Log::error('Request analysis failed unexpectedly.', $context);
        }

        return [
            'id' => (int) $aiResult->id,
            'status' => $status,
            'mode' => $mode,
            'safety_risk' => $safetyRisk,
            'needs_manual_department' => $needsManualDepartment,
            'suggestion' => [
                'department' => $department === null
                    ? null
                    : (new DepartmentResource($department))->toArray(request()),
                'category' => $category === null
                    ? null
                    : (new CategoryResource($category))->toArray(request()),
                'type' => $type,
                'priority' => $priority,
                'summary' => $summary,
            ],
            'solution' => $solution,
        ];
    }

    private function departmentForTriage(TriageResult $result): ?Department
    {
        if ($result->departmentSlug === null) {
            return null;
        }

        return Department::query()->where('slug', $result->departmentSlug)->first();
    }

    private function categoryForTriage(?Department $department, TriageResult $result): ?Category
    {
        if ($department === null || $result->categoryKey === null) {
            return null;
        }

        return Category::query()
            ->where('department_id', $department->id)
            ->where('key', $result->categoryKey)
            ->where('is_active', true)
            ->first();
    }

    /**
     * @param  array{title: string, description: string}  $data
     * @return array{?RagResult, string, ?string, ?string, array{status: string, steps: list<string>, sources: list<array{article_id: int, title: string}>}}
     */
    private function answerWithRag(
        Closure $remainingSeconds,
        array $data,
        Department $department,
        string $locale,
        int $studentId,
        ?TriageResult $triageResult,
    ): array {
        $minimumRemainingSeconds = max(0.0, (float) config('ai.analyze.min_seconds_for_rag', 8));

        if ($remainingSeconds() < $minimumRemainingSeconds) {
            return [
                null,
                'unavailable',
                'skipped',
                null,
                ['status' => 'unavailable', 'steps' => [], 'sources' => []],
            ];
        }

        $question = $data['title']."\n".$data['description'];
        $question = mb_substr(
            $question,
            0,
            max(0, (int) config('ai.rag.max_query_chars', 600)),
            'UTF-8',
        );
        $ragResult = $this->ragService->answer(
            new RagInput(
                $question,
                $department->slug,
                $locale,
                $triageResult?->safetyRisk ?? false,
                $studentId,
            ),
            $remainingSeconds,
        );
        $ragStatus = $ragResult->status->value;
        $ragReason = $ragResult->reason?->value;

        if ($ragResult->status === RagStatus::FAILED) {
            return [
                $ragResult,
                'unavailable',
                $ragStatus,
                $ragReason,
                ['status' => 'unavailable', 'steps' => [], 'sources' => []],
            ];
        }

        return [
            $ragResult,
            'success',
            $ragStatus,
            $ragReason,
            [
                'status' => $ragStatus,
                'steps' => $ragResult->status === RagStatus::ANSWERED ? $ragResult->steps : [],
                'sources' => $ragResult->status === RagStatus::ANSWERED
                    ? array_map(
                        static fn ($source): array => [
                            'article_id' => $source->articleId,
                            'title' => $source->title,
                        ],
                        $ragResult->sources,
                    )
                    : [],
            ],
        ];
    }

    private function totalTokens(?TriageResult $triage, ?RagResult $rag): ?int
    {
        $tokens = array_filter(
            [$triage?->totalTokens, $rag?->totalTokens],
            static fn (?int $value): bool => $value !== null,
        );

        return $tokens === [] ? null : array_sum($tokens);
    }

    /**
     * @return array<string, int>|null
     */
    private function ragStats(?RagResult $result): ?array
    {
        if ($result === null) {
            return null;
        }

        return [
            'retrieved' => $result->stats['retrieved'],
            'used_for_answer' => $result->stats['usedForAnswer'],
            'department_mismatch' => $result->stats['departmentMismatch'],
            'unknown_marker' => $result->stats['unknownMarker'],
            'below_threshold' => $result->stats['belowThreshold'],
            'stale' => $result->stats['stale'],
        ];
    }

    /**
     * @return list<array{article_id: int, score: float}>
     */
    private function ragSources(?RagResult $result): array
    {
        if ($result === null) {
            return [];
        }

        return array_map(
            static fn ($source): array => [
                'article_id' => $source->articleId,
                'score' => $source->score,
            ],
            $result->sources,
        );
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) max(0.0, (($this->clock)() - $startedAt) * 1_000);
    }
}
