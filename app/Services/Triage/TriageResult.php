<?php

namespace App\Services\Triage;

use App\Enums\RequestPriority;
use App\Enums\RequestType;
use App\Enums\TriageStatus;
use App\Services\Dify\Exceptions\DifyExceptionKind;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class TriageResult
{
    /**
     * @param  list<string>  $matchedSafetyTerms
     * @param  list<string>  $issues
     * @param  array<string, mixed>|null  $rawOutput
     */
    public function __construct(
        public TriageStatus $status,
        public ?string $departmentSlug,
        public ?string $categoryKey,
        public ?RequestType $type,
        public ?RequestPriority $priority,
        public bool $safetyRisk,
        public array $matchedSafetyTerms,
        public ?string $summary,
        public bool $needsManualReview,
        public array $issues,
        public ?DifyExceptionKind $errorKind,
        public int $latencyMs,
        public ?string $workflowRunId,
        public ?int $totalTokens,
        public ?array $rawOutput,
    ) {}
}
