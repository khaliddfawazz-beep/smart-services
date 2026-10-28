<?php

namespace App\Filament\Admin\Resources\KnowledgeArticles\Pages;

use App\Filament\Admin\Resources\KnowledgeArticles\KnowledgeArticleResource;
use App\Models\KnowledgeArticle;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// Filament v4 docs: https://filamentphp.com/docs/4.x/resources/creating-records.md
class CreateKnowledgeArticle extends CreateRecord
{
    protected static string $resource = KnowledgeArticleResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->isDepartmentHead() && $user->department_id, 403);

        unset($data['department_id'], $data['created_by'], $data['updated_by']);

        $record = new KnowledgeArticle();
        $record->fill($data);
        $record->forceFill([
            'department_id' => $user->department_id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $record->save();

        return $record;
    }
}
