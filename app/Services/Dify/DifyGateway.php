<?php

namespace App\Services\Dify;

/**
 * @see https://laravel.com/docs/12.x/container#binding-interfaces-to-implementations
 */
interface DifyGateway
{
    public function retrieve(
        string $query,
        string $departmentSlug,
        int $topK = 3,
        ?float $timeoutSeconds = null,
    ): RetrievalResult;

    public function runTriage(
        string $studentText,
        string $catalogJson,
        string $user,
        ?float $timeoutSeconds = null,
    ): WorkflowResult;

    public function runAnswer(
        string $question,
        string $passagesJson,
        string $locale,
        string $user,
        ?float $timeoutSeconds = null,
    ): WorkflowResult;
}
