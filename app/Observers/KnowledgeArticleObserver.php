<?php

namespace App\Observers;

use App\Jobs\SyncDepartmentKnowledgeJob;
use App\Models\KnowledgeArticle;

/**
 * @see https://laravel.com/docs/12.x/eloquent#observers
 * @see https://laravel.com/docs/12.x/queues#jobs-and-database-transactions
 */
class KnowledgeArticleObserver
{
    public function created(KnowledgeArticle $article): void
    {
        $this->dispatchFor($article);
    }

    public function updated(KnowledgeArticle $article): void
    {
        $this->dispatchFor($article);
    }

    public function deleted(KnowledgeArticle $article): void
    {
        $this->dispatchFor($article);
    }

    private function dispatchFor(KnowledgeArticle $article): void
    {
        SyncDepartmentKnowledgeJob::dispatch((int) $article->department_id)
            ->onConnection('database')
            ->afterCommit();
    }
}
