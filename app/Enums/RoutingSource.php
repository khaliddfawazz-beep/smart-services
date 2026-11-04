<?php

namespace App\Enums;

/**
 * @see https://laravel.com/docs/12.x/eloquent-mutators#enum-casting
 */
enum RoutingSource: string
{
    case AI = 'ai';
    case STUDENT_MANUAL = 'student_manual';
    case HEAD_REDIRECT = 'head_redirect';
}
