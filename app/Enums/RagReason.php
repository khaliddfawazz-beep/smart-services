<?php

namespace App\Enums;

/**
 * @see https://www.php.net/manual/en/language.enumerations.php
 */
enum RagReason: string
{
    case INVALID_DEPARTMENT = 'invalid_department';
    case DIFY_ERROR = 'dify_error';
    case NO_PASSAGES = 'no_passages';
    case BELOW_THRESHOLD = 'below_threshold';
    case FALLBACK = 'fallback';
    case INVALID_OUTPUT = 'invalid_output';
    case MODEL_DECLINED = 'model_declined';
    case INVALID_CITATIONS = 'invalid_citations';
}
