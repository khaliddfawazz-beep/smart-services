<?php

namespace App\Enums;

enum RequestType: string
{
    case ISSUE = 'issue';
    case SERVICE_REQUEST = 'service_request';
    case INQUIRY = 'inquiry';
}
