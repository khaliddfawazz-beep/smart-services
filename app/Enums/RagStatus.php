<?php

namespace App\Enums;

/**
 * @see https://www.php.net/manual/en/language.enumerations.php
 */
enum RagStatus: string
{
    case ANSWERED = 'answered';
    case NO_ANSWER = 'no_answer';
    case SAFETY_BLOCKED = 'safety_blocked';
    case FAILED = 'failed';
}
