<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestType: string implements HasLabel, HasColor
{
    case ISSUE = 'issue';
    case SERVICE_REQUEST = 'service_request';
    case INQUIRY = 'inquiry';

    public function getLabel(): string
    {
        return __('requests.type.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::ISSUE => 'danger',
            self::SERVICE_REQUEST => 'info',
            self::INQUIRY => 'gray',
        };
    }
}
