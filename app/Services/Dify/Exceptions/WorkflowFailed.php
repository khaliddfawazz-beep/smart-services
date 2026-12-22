<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class WorkflowFailed extends DifyException
{
    public function __construct(
        string $error,
        string $endpoint,
        int $latencyMs,
        ?string $status = null,
        ?int $httpStatus = null,
        ?string $workflowRunId = null,
        ?string $taskId = null,
    ) {
        parent::__construct(
            DifyExceptionKind::WorkflowFailed,
            $error,
            $httpStatus,
            $endpoint,
            $latencyMs,
            $workflowRunId,
            $taskId,
        );
    }
}
