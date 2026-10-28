<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

// Filament v4 docs: https://filamentphp.com/docs/4.x/advanced/enums.md
enum KnowledgeArticleSyncStatus: string implements HasLabel, HasColor
{
    case NOT_SYNCED = 'not_synced';

    public function getLabel(): string
    {
        return __('knowledge_articles.sync_status.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NOT_SYNCED => 'gray',
        };
    }
}