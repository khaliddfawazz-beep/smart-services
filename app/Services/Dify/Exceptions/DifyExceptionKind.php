<?php

namespace App\Services\Dify\Exceptions;

/**
 * @see https://www.php.net/manual/en/language.enumerations.php
 */
enum DifyExceptionKind: string
{
    case NotConfigured = 'not_configured';
    case Unreachable = 'unreachable';
    case Unauthorized = 'unauthorized';
    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case BadRequest = 'bad_request';
    case InvalidOutput = 'invalid_output';
    case WorkflowFailed = 'workflow_failed';
}
