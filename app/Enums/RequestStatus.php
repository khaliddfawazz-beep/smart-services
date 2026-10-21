<?php

namespace App\Enums;

enum RequestStatus: string
{
    case NEW = 'new';
    case ROUTED = 'routed';
    case IN_PROGRESS = 'in_progress';
    case RESOLVED = 'resolved';
    case CLOSED = 'closed';
    case REDIRECTED = 'redirected';
}
