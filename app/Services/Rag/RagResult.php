<?php

namespace App\Services\Rag;

use App\Enums\RagReason;
use App\Enums\RagStatus;
use App\Services\Dify\Exceptions\DifyExceptionKind;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class RagResult
{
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
     * }  $stats
     * @param  list<string>  $issues
     */
    public function __construct(
        public RagStatus $status,
        public ?RagReason $reason,
        public array $steps,
        public array $sources,
        public array $stats,
        public ?int $retrievalLatencyMs,
        public ?int $answerLatencyMs,
        public ?string $workflowRunId,
        public ?int $totalTokens,
        public ?DifyExceptionKind $errorKind,
        public array $issues,
    ) {}
}
