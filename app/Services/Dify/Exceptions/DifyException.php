<?php

namespace App\Services\Dify\Exceptions;

use RuntimeException;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class DifyException extends RuntimeException
{
    public function __construct(
        public readonly DifyExceptionKind $kind,
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $endpoint = null,
        public readonly ?int $latencyMs = null,
        public readonly ?string $workflowRunId = null,
        public readonly ?string $taskId = null,
    ) {
        parent::__construct($message);
    }
}
