<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestStatus: string implements HasLabel, HasColor
{
    case NEW = 'new';
    case IN_PROGRESS = 'in_progress';
    case RESOLVED = 'resolved';
    case CLOSED = 'closed';

    public function allowsStatusChange(): bool
    {
        return $this->allowedTransitions() !== [];
    }

    public function allowsRedirect(): bool
    {
        return in_array($this, [self::NEW, self::IN_PROGRESS], true);
    }

    public function allowsClassification(): bool
    {
        return in_array($this, [self::NEW, self::IN_PROGRESS], true);
    }

    public function allowsNote(): bool
    {
        return $this !== self::CLOSED;
    }

    /**
     * @return array<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::NEW => [self::IN_PROGRESS],
            self::IN_PROGRESS => [self::RESOLVED, self::CLOSED],
            self::RESOLVED => [self::CLOSED],
            self::CLOSED => [],
        };
    }

    public function getLabel(): string
    {
        return __('requests.status.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NEW => 'info',
            self::IN_PROGRESS => 'warning',
            self::RESOLVED => 'success',
            self::CLOSED => 'gray',
        };
    }
}
