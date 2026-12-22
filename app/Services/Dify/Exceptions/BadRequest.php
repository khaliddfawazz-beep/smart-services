<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class BadRequest extends DifyException
{
    public function __construct(string $message, int $status, string $endpoint, int $latencyMs)
    {
        parent::__construct(
            DifyExceptionKind::BadRequest,
            $message,
            $status,
            $endpoint,
            $latencyMs,
        );
    }
}
