<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class RateLimited extends DifyException
{
    public function __construct(
        int $status,
        string $endpoint,
        int $latencyMs,
        public readonly ?int $retryAfterSeconds,
        string $diagnostics = '',
    ) {
        $message = 'Dify rate limit exceeded.';

        parent::__construct(
            DifyExceptionKind::RateLimited,
            $diagnostics === '' ? $message : $message.' '.$diagnostics,
            $status,
            $endpoint,
            $latencyMs,
        );
    }
}
