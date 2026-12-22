<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.exceptions.php
 */
class NotConfigured extends DifyException
{
    public function __construct(string $configKey, ?string $endpoint = null, ?int $latencyMs = null)
    {
        parent::__construct(
            DifyExceptionKind::NotConfigured,
            "Dify setting [{$configKey}] is not configured.",
            endpoint: $endpoint,
            latencyMs: $latencyMs,
        );
    }
}
