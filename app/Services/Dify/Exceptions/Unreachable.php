<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class Unreachable extends DifyException
{
    public function __construct(string $endpoint, int $latencyMs)
    {
        parent::__construct(
            DifyExceptionKind::Unreachable,
            'Dify could not be reached.',
            endpoint: $endpoint,
            latencyMs: $latencyMs,
        );
    }
}
