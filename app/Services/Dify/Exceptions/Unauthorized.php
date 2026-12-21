<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class Unauthorized extends DifyException
{
    public function __construct(int $status, string $endpoint, int $latencyMs, string $diagnostics = '')
    {
        $message = 'Dify rejected the configured credentials.';

        parent::__construct(
            DifyExceptionKind::Unauthorized,
            $diagnostics === '' ? $message : $message.' '.$diagnostics,
            $status,
            $endpoint,
            $latencyMs,
        );
    }
}
