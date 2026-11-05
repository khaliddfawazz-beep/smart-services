<?php

namespace App\Providers;

use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Policies\DepartmentPolicy;
use App\Policies\KnowledgeArticlePolicy;
use App\Policies\RequestEventPolicy;
use App\Policies\ServiceRequestPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as BaseAuthServiceProvider;

class AuthServiceProvider extends BaseAuthServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        ServiceRequest::class => ServiceRequestPolicy::class,
        RequestEvent::class => RequestEventPolicy::class,
        KnowledgeArticle::class => KnowledgeArticlePolicy::class,
        Department::class => DepartmentPolicy::class,
    ];

    public function boot(): void
    {
        $this->registerPolicies();
    }
}
