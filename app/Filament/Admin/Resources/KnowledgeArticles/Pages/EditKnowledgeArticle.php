<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Pages;

use App\Filament\Admin\Resources\KnowledgeArticles\KnowledgeArticleResource;
use App\Models\KnowledgeArticle;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/editing-records.md
class EditKnowledgeArticle extends EditRecord
{
    protected static string $resource = KnowledgeArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $user = Auth::user();
        abort_unless($record instanceof KnowledgeArticle && $user instanceof User && $user->isDepartmentHead(), 403);

        unset($data['department_id'], $data['created_by'], $data['updated_by']);

        $record->fill($data);
        $record->forceFill(['updated_by' => $user->id]);
        $record->save();

        return $record;
    }
}
