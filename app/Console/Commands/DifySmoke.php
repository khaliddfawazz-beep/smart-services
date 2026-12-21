<?php

namespace App\Console\Commands;

use App\Services\Dify\DifyClient;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\WorkflowResult;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use JsonException;

/**
 * @see https://laravel.com/docs/12.x/artisan#command-structure
 */
class DifySmoke extends Command
{
    protected $signature = 'dify:smoke {--only= : Run only retrieve, triage, or answer}';

    protected $description = 'Manually smoke-test the configured Dify transport.';

    public function handle(DifyClient $client): int
    {
        if (app()->environment('production')) {
            $this->error('The Dify smoke command cannot run in production.');

            return self::FAILURE;
        }

        $only = $this->option('only') ?: null;

        if ($only !== null && $only !== '' && ! in_array($only, ['retrieve', 'triage', 'answer'], true)) {
            $this->error('The --only option must be retrieve, triage, or answer.');

            return self::FAILURE;
        }

        $failed = false;

        if ($only === null || $only === '' || $only === 'retrieve') {
            foreach ([
                ['it_support', 'كيف أصلح انقطاع الإنترنت في المخبر؟'],
                ['maintenance_facilities', 'كيف أبلغ عن عطل في مرافق الجامعة؟'],
                ['student_affairs', 'كيف أحصل على وثيقة جامعية؟'],
            ] as [$departmentSlug, $query]) {
                $failed = $this->smokeRetrieval($client, $departmentSlug, $query) || $failed;
            }
        }

        if ($only === null || $only === '' || $only === 'triage') {
            $catalogJson = json_encode([
                'departments' => [
                    [
                        'slug' => 'it_support',
                        'category_keys' => ['network', 'accounts', 'hardware', 'printers', 'software', 'other'],
                    ],
                    [
                        'slug' => 'maintenance_facilities',
                        'category_keys' => ['electricity', 'plumbing', 'hvac', 'furniture', 'cleaning', 'other'],
                    ],
                    [
                        'slug' => 'student_affairs',
                        'category_keys' => ['documents', 'registration', 'student_card', 'schedules_exams', 'other'],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $failed = $this->smokeWorkflow(
                $client,
                'triage',
                fn (): WorkflowResult => $client->runTriage(
                    'النت مقطوع في مخبر 3',
                    $catalogJson,
                    'dify-smoke-command',
                ),
            ) || $failed;
        }

        if ($only === null || $only === '' || $only === 'answer') {
            $passagesJson = json_encode([
                [
                    'content' => 'اتصل بشبكة Wi-Fi الجامعية باستخدام بيانات حسابك الجامعي. إذا تعذر الاتصال، تحقق من تفعيل Wi-Fi ثم تواصل مع IT Support.',
                    'metadata' => ['department_slug' => 'it_support'],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $failed = $this->smokeWorkflow(
                $client,
                'answer',
                fn (): WorkflowResult => $client->runAnswer(
                    'كيف أتصل بشبكة Wi-Fi في الجامعة؟',
                    $passagesJson,
                    'ar',
                    'dify-smoke-command',
                ),
            ) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function smokeRetrieval(DifyClient $client, string $departmentSlug, string $query): bool
    {
        $label = 'retrieve '.$departmentSlug;
        $startedAt = hrtime(true);

        try {
            $result = $client->retrieve($query, $departmentSlug);
        } catch (DifyException $exception) {
            $this->reportFailure($label, $exception);
            $this->captureResponse($client, $label, $this->latencyMs($startedAt));

            return true;
        }

        $rawBody = $client->takeLastRawResponseBody();
        $metadata = $this->rawMetadata($rawBody);
        $metadataJson = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $topScore = $result->passages === []
            ? 'null'
            : (string) max(array_map(fn ($passage): float => $passage->score, $result->passages));
        $whitespace = $this->hasMetadataWhitespace($metadata);

        $this->line(
            "OK {$label} kind=none latencyMs={$result->latencyMs} records=".count($result->passages).
            " topScore={$topScore} metadata={$metadataJson}".($whitespace ? ' WHITESPACE' : ''),
        );

        return ! $this->writeCapture($rawBody, $label, $result->latencyMs);
    }

    private function smokeWorkflow(DifyClient $client, string $name, callable $call): bool
    {
        $startedAt = hrtime(true);

        try {
            $result = $call();
        } catch (DifyException $exception) {
            $this->reportFailure($name, $exception);
            $this->captureResponse($client, $name, $this->latencyMs($startedAt));

            return true;
        }

        $keys = array_keys($result->output);
        $keysJson = json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->line("OK {$name} kind=none latencyMs={$result->latencyMs} outputKeys={$keysJson}");

        return ! $this->captureResponse($client, $name, $result->latencyMs);
    }

    private function reportFailure(string $label, DifyException $exception): void
    {
        $latencyMs = $exception->latencyMs ?? 0;
        $this->line("FAIL {$label} kind={$exception->kind->value} latencyMs={$latencyMs}");
    }

    private function captureResponse(DifyClient $client, string $label, int $latencyMs): bool
    {
        $body = $client->takeLastRawResponseBody();

        return $body === null || $this->writeCapture($body, $label, $latencyMs);
    }

    private function writeCapture(string $body, string $label, int $latencyMs): bool
    {
        $directory = (string) config('dify.capture_path', storage_path('app/dify-capture'));

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->line("FAIL capture {$label} kind=capture_failed latencyMs={$latencyMs}");

            return false;
        }

        $filename = gmdate('Ymd-His').'-'.Str::uuid().'-'.Str::slug($label).'.json';

        if (@file_put_contents(rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename, $body, LOCK_EX) === false) {
            $this->line("FAIL capture {$label} kind=capture_failed latencyMs={$latencyMs}");

            return false;
        }

        return true;
    }

    /**
     * @return list<array<mixed>>
     */
    private function rawMetadata(?string $body): array
    {
        if ($body === null) {
            return [];
        }

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        $records = is_array($payload) && is_array($payload['records'] ?? null) ? $payload['records'] : [];
        $metadata = [];

        foreach ($records as $record) {
            $segment = is_array($record) && is_array($record['segment'] ?? null) ? $record['segment'] : [];
            $document = is_array($segment['document'] ?? null) ? $segment['document'] : [];
            $value = $document['doc_metadata'] ?? null;

            if (is_array($value)) {
                $metadata[] = $value;
            }
        }

        return $metadata;
    }

    /**
     * @param  list<array<mixed>>  $metadata
     */
    private function hasMetadataWhitespace(array $metadata): bool
    {
        foreach ($metadata as $values) {
            foreach ($values as $key => $value) {
                if (is_string($value) && trim($value) !== $value) {
                    return true;
                }

                if (is_array($value) && is_string($value['value'] ?? null) && trim($value['value']) !== $value['value']) {
                    return true;
                }
            }
        }

        return false;
    }

    private function latencyMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }
}
