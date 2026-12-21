<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class InvalidOutput extends DifyException
{
    public function __construct(
        string $endpoint,
        int $latencyMs,
        ?int $status = null,
        ?string $workflowRunId = null,
        ?string $taskId = null,
    ) {
        parent::__construct(
            DifyExceptionKind::InvalidOutput,
            'Dify returned an invalid response.',
            $status,
            $endpoint,
            $latencyMs,
            $workflowRunId,
            $taskId,
        );
    }
}
