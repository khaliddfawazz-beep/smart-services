<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * @see https://laravel.com/docs/12.x/errors#rendering-exceptions
 */
class IdempotencyKeyReusedException extends RuntimeException
{
}
