<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class ServerError extends DifyException
{
    public function __construct(int $status, string $endpoint, int $latencyMs, string $diagnostics = '')
    {
        $message = 'Dify returned a server error.';

        parent::__construct(
            DifyExceptionKind::ServerError,
            $diagnostics === '' ? $message : $message.' '.$diagnostics,
            $status,
            $endpoint,
            $latencyMs,
        );
    }
}
