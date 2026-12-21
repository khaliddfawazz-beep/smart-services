<?php

namespace App\Enums;

/**
 * @see https://www.php.net/manual/en/language.enumerations.php
 */
enum KnowledgeSyncStatus: string
{
    case PENDING = 'pending';
    case INDEXING = 'indexing';
    case INDEXED = 'indexed';
    case FAILED = 'failed';
    case DISABLED = 'disabled';
}
