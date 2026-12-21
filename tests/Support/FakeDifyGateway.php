<?php

namespace Tests\Support;

use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\RetrievalResult;
use App\Services\Dify\RetrievedPassage;
use App\Services\Dify\WorkflowResult;
use Closure;

/**
 * @see https://laravel.com/docs/12.x/container#binding-interfaces-to-implementations
 */
class FakeDifyGateway implements DifyGateway
{
    public array $calls = [];

    private RetrievalResult $retrievalResult;

    private WorkflowResult $triageResult;

    private WorkflowResult $answerResult;

    private ?DifyException $triageException;

    private ?DifyException $retrievalException;

    private ?DifyException $answerException;

    private ?Closure $onCall;

    public function __construct(
        ?RetrievalResult $retrievalResult = null,
        ?WorkflowResult $triageResult = null,
        ?WorkflowResult $answerResult = null,
        ?DifyException $triageException = null,
        ?DifyException $retrievalException = null,
        ?DifyException $answerException = null,
        ?Closure $onCall = null,
    ) {
        $this->retrievalResult = $retrievalResult ?? new RetrievalResult([
            new RetrievedPassage(1.0, 'Fake passage', null, null, []),
        ], 0);
        $this->triageResult = $triageResult ?? new WorkflowResult([], false, null, null, null, null, null, 0);
        $this->answerResult = $answerResult ?? new WorkflowResult([], false, null, null, null, null, null, 0);
        $this->triageException = $triageException;
        $this->retrievalException = $retrievalException;
        $this->answerException = $answerException;
        $this->onCall = $onCall;
    }

    public function retrieve(
        string $query,
        string $departmentSlug,
        int $topK = 3,
        ?float $timeoutSeconds = null,
    ): RetrievalResult {
        $this->calls[] = [
            'method' => 'retrieve',
            'arguments' => [$query, $departmentSlug, $topK],
            'timeout' => $timeoutSeconds,
        ];
        if ($this->onCall !== null) {
            ($this->onCall)('retrieve', $timeoutSeconds);
        }

        if ($this->retrievalException !== null) {
            throw $this->retrievalException;
        }

        return $this->retrievalResult;
    }

    public function runTriage(
        string $studentText,
        string $catalogJson,
        string $user,
        ?float $timeoutSeconds = null,
    ): WorkflowResult {
        $this->calls[] = [
            'method' => 'runTriage',
            'arguments' => [$studentText, $catalogJson, $user],
            'timeout' => $timeoutSeconds,
        ];
        if ($this->onCall !== null) {
            ($this->onCall)('runTriage', $timeoutSeconds);
        }

        if ($this->triageException !== null) {
            throw $this->triageException;
        }

        return $this->triageResult;
    }

    public function runAnswer(
        string $question,
        string $passagesJson,
        string $locale,
        string $user,
        ?float $timeoutSeconds = null,
    ): WorkflowResult {
        $this->calls[] = [
            'method' => 'runAnswer',
            'arguments' => [$question, $passagesJson, $locale, $user],
            'timeout' => $timeoutSeconds,
        ];
        if ($this->onCall !== null) {
            ($this->onCall)('runAnswer', $timeoutSeconds);
        }

        if ($this->answerException !== null) {
            throw $this->answerException;
        }

        return $this->answerResult;
    }
}
