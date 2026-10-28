<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestStatus: string implements HasLabel, HasColor
{
    case NEW = 'new';
    case ROUTED = 'routed';
    case IN_PROGRESS = 'in_progress';
    case RESOLVED = 'resolved';
    case CLOSED = 'closed';
    case REDIRECTED = 'redirected';

    public function getLabel(): string
    {
        return __('requests.status.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NEW => 'info',
            self::ROUTED => 'primary',
            self::IN_PROGRESS => 'warning',
            self::RESOLVED => 'success',
            self::CLOSED => 'gray',
            self::REDIRECTED => 'danger',
        };
    }
}
