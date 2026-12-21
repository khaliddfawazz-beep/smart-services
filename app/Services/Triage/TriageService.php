<?php

namespace App\Services\Triage;

use App\Enums\RequestPriority;
use App\Enums\RequestType;
use App\Enums\TriageStatus;
use App\Models\Category;
use App\Models\Department;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\Exceptions\Unreachable;
use App\Services\Dify\WorkflowResult;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * @see https://laravel.com/docs/12.x/logging#writing-log-messages
 */
class TriageService
{
    public function __construct(
        private readonly DifyGateway $gateway,
        private readonly TriageCatalogBuilder $catalogBuilder,
        private readonly SafetyKeywordDetector $safetyKeywordDetector,
    ) {}

    public function analyze(TriageInput $input, int $studentId, ?Closure $remainingSeconds = null): TriageResult
    {
        $studentText = $input->studentText();
        $matchedSafetyTerms = $this->safetyKeywordDetector->detect($studentText);
        $catalogJson = $this->catalogBuilder->toJson();
        $startedAt = hrtime(true);

        try {
            $timeoutSeconds = $remainingSeconds === null
                ? null
                : min(
                    (float) config('dify.timeouts.triage_workflow', 15),
                    max(0.0, $remainingSeconds()),
                );

            if ($timeoutSeconds !== null && $timeoutSeconds <= 0) {
                throw new Unreachable('workflows/run', 0);
            }

            $workflowResult = $this->gateway->runTriage(
                $studentText,
                $catalogJson,
                'student-'.$studentId,
                $timeoutSeconds,
            );
        } catch (DifyException $exception) {
            $latencyMs = $exception->latencyMs ?? (int) ((hrtime(true) - $startedAt) / 1_000_000);
            $result = $this->emptyResult(
                TriageStatus::FAILED,
                $matchedSafetyTerms,
                true,
                $exception->kind,
                $latencyMs,
                $exception->workflowRunId,
            );
            $this->logResult($result);

            return $result;
        }

        $result = $this->validate($workflowResult, $matchedSafetyTerms);
        $this->logResult($result);

        return $result;
    }

    /**
     * @param  list<string>  $matchedSafetyTerms
     */
    private function validate(WorkflowResult $workflowResult, array $matchedSafetyTerms): TriageResult
    {
        if ($workflowResult->usedFallback) {
            $result = $this->emptyResult(
                TriageStatus::FALLBACK,
                $matchedSafetyTerms,
                true,
                null,
                $workflowResult->latencyMs,
                $workflowResult->workflowRunId,
                $workflowResult->totalTokens,
                $workflowResult->output,
            );

            return $result;
        }

        $output = $workflowResult->output;
        $expectedKeys = [
            'department_slug',
            'category_key',
            'type',
            'priority',
            'safety_risk',
            'summary',
            'needs_manual_review',
        ];

        foreach ($expectedKeys as $key) {
            if (! array_key_exists($key, $output)) {
                $result = $this->emptyResult(
                    TriageStatus::INVALID_OUTPUT,
                    $matchedSafetyTerms,
                    true,
                    null,
                    $workflowResult->latencyMs,
                    $workflowResult->workflowRunId,
                    $workflowResult->totalTokens,
                    $output,
                    ['invalid_output'],
                );

                return $result;
            }
        }

        $issues = [];
        $department = $this->findDepartment($output['department_slug']);

        if ($department === null) {
            $issues[] = 'unknown_department';
        }

        $categoryKey = $this->findActiveCategoryKey($department, $output['category_key']);

        if ($categoryKey === null) {
            $issues[] = 'category_not_in_department';
        }

        $type = is_string($output['type']) ? RequestType::tryFrom($output['type']) : null;

        if ($type === null) {
            $issues[] = 'invalid_type';
        }

        $priority = is_string($output['priority']) ? RequestPriority::tryFrom($output['priority']) : null;

        if ($priority === null) {
            $issues[] = 'invalid_priority';
        }

        $summary = $this->summary($output['summary']);

        $result = new TriageResult(
            TriageStatus::SUCCESS,
            $department?->slug,
            $categoryKey,
            $type,
            $priority,
            $matchedSafetyTerms !== [] || $output['safety_risk'] === true,
            $matchedSafetyTerms,
            $summary,
            $department === null || $output['needs_manual_review'] === true,
            $issues,
            null,
            $workflowResult->latencyMs,
            $workflowResult->workflowRunId,
            $workflowResult->totalTokens,
            $output,
        );

        return $result;
    }

    private function findDepartment(mixed $value): ?Department
    {
        if (! is_string($value)) {
            return null;
        }

        $slug = mb_strtolower(trim($value), 'UTF-8');

        return Department::query()
            ->orderBy('id')
            ->get(['id', 'slug'])
            ->first(fn (Department $department): bool => mb_strtolower(trim($department->slug), 'UTF-8') === $slug);
    }

    private function findActiveCategoryKey(?Department $department, mixed $value): ?string
    {
        if ($department === null || ! is_string($value)) {
            return null;
        }

        $category = Category::query()
            ->where('department_id', $department->id)
            ->where('is_active', true)
            ->get(['key'])
            ->first(static fn (Category $category): bool => $category->key === $value);

        return $category?->key;
    }

    private function summary(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $summary = strip_tags($value);
        $summary = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $summary) ?? '';
        $summary = trim($summary);

        if ($summary === '') {
            return null;
        }

        $maxChars = max(0, (int) config('ai.summary_max_chars', 300));
        $summary = mb_substr($summary, 0, $maxChars, 'UTF-8');

        return $summary === '' ? null : $summary;
    }

    /**
     * @param  list<string>  $matchedSafetyTerms
     * @param  list<string>  $issues
     * @param  array<string, mixed>|null  $rawOutput
     */
    private function emptyResult(
        TriageStatus $status,
        array $matchedSafetyTerms,
        bool $needsManualReview,
        ?DifyExceptionKind $errorKind,
        int $latencyMs,
        ?string $workflowRunId,
        ?int $totalTokens = null,
        ?array $rawOutput = null,
        array $issues = [],
    ): TriageResult {
        return new TriageResult(
            $status,
            null,
            null,
            null,
            null,
            $matchedSafetyTerms !== [],
            $matchedSafetyTerms,
            null,
            $needsManualReview,
            $issues,
            $errorKind,
            $latencyMs,
            $workflowRunId,
            $totalTokens,
            $rawOutput,
        );
    }

    private function logResult(TriageResult $result): void
    {
        Log::info('Triage analysis completed.', [
            'status' => $result->status->value,
            'latency_ms' => $result->latencyMs,
        ]);
    }
}
