<?php

namespace App\Enums;

/**
 * @see https://www.php.net/manual/en/language.enumerations.php
 */
enum TriageStatus: string
{
    case SUCCESS = 'success';
    case FALLBACK = 'fallback';
    case INVALID_OUTPUT = 'invalid_output';
    case FAILED = 'failed';
}
