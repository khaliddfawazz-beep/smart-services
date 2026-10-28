<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\KnowledgeArticle;
use App\Models\User;

class KnowledgeArticlePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::DEPARTMENT_HEAD
            && $user->department_id !== null;
    }

    public function view(User $user, KnowledgeArticle $knowledgeArticle): bool
    {
        return $this->canAccessDepartment($user, $knowledgeArticle);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, KnowledgeArticle $knowledgeArticle): bool
    {
        return $this->canAccessDepartment($user, $knowledgeArticle);
    }

    public function delete(User $user, KnowledgeArticle $knowledgeArticle): bool
    {
        return $this->canAccessDepartment($user, $knowledgeArticle);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    private function canAccessDepartment(User $user, KnowledgeArticle $knowledgeArticle): bool
    {
        return $this->viewAny($user)
            && (int) $knowledgeArticle->department_id === (int) $user->department_id;
    }
}
