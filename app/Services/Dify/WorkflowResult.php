<?php

namespace App\Services\Dify;

/**
 * @see https://www.php.net/manual/en/language.oop5.basic.php#language.oop5.basic.class.readonly
 */
readonly class WorkflowResult
{
    /**
     * @param  array<string, mixed>  $output
     */
    public function __construct(
        public array $output,
        public bool $usedFallback,
        public ?string $status,
        public ?string $workflowRunId,
        public ?string $taskId,
        public ?float $elapsedTimeSeconds,
        public ?int $totalTokens,
        public int $latencyMs,
    ) {}
}
