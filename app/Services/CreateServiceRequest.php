<?php

namespace App\Services;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RoutingSource;
use App\Exceptions\IdempotencyKeyReusedException;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\PendingUpload;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * @see https://laravel.com/docs/12.x/database#database-transactions
 */
class CreateServiceRequest
{
    /**
     * @param  array{title: string, description: string, location?: ?string, department_id: int|string, attachment_id?: ?string, analysis_id?: int|string|null}  $data
     */
    public function handle(User $student, array $data, ?string $idempotencyKey = null): ServiceRequest
    {
        Gate::forUser($student)->authorize('create', ServiceRequest::class);
        $attachmentId = $data['attachment_id'] ?? null;
        $analysisId = isset($data['analysis_id']) ? (int) $data['analysis_id'] : null;
        $payloadHash = $idempotencyKey === null ? null : $this->payloadHash($data);
        $legacyPayloadHashes = [];
        if ($idempotencyKey !== null && $analysisId === null) {
            $legacyPayloadHashes[] = $this->payloadHash($data, includeAnalysisId: false);

            if ($attachmentId === null) {
                $legacyPayloadHashes[] = $this->payloadHash(
                    $data,
                    includeAttachmentId: false,
                    includeAnalysisId: false,
                );
            }
        }

        try {
            return DB::transaction(function () use (
                $student,
                $data,
                $attachmentId,
                $analysisId,
                $idempotencyKey,
                $payloadHash,
                $legacyPayloadHashes,
            ): ServiceRequest {
                if ($idempotencyKey !== null) {
                    $existingRequest = ServiceRequest::query()
                        ->with('currentDepartment')
                        ->where('student_id', $student->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existingRequest !== null) {
                        $this->ensureSamePayload($existingRequest, $payloadHash, $legacyPayloadHashes);

                        return $existingRequest;
                    }
                }

                $pendingUpload = null;

                if ($attachmentId !== null) {
                    $pendingUpload = PendingUpload::query()
                        ->whereKey($attachmentId)
                        ->where('student_id', $student->id)
                        ->whereNull('claimed_at')
                        ->where('expires_at', '>', now())
                        ->lockForUpdate()
                        ->first();

                    if ($pendingUpload === null) {
                        if ($idempotencyKey !== null) {
                            $existingRequest = ServiceRequest::query()
                                ->with('currentDepartment')
                                ->where('student_id', $student->id)
                                ->where('idempotency_key', $idempotencyKey)
                                ->first();

                            if ($existingRequest !== null) {
                                $this->ensureSamePayload($existingRequest, $payloadHash, $legacyPayloadHashes);

                                return $existingRequest;
                            }
                        }

                        throw ValidationException::withMessages([
                            'attachment_id' => [__('api.validation.invalid_attachment')],
                        ]);
                    }
                }

                $analysis = null;
                if ($analysisId !== null) {
                    $analysis = AiResult::query()
                        ->where('student_id', $student->id)
                        ->lockForUpdate()
                        ->find($analysisId);

                    $linkExpiresAt = now()->subHours((int) config('ai.analyze.link_ttl_hours', 24));

                    if (
                        $analysis === null
                        || $analysis->outcome !== null
                        || $analysis->ticket()->exists()
                        || $analysis->created_at->lt($linkExpiresAt)
                    ) {
                        throw ValidationException::withMessages([
                            'analysis_id' => [__('api.validation.invalid_analysis')],
                        ]);
                    }
                }

                $matchesSuggestedDepartment = $analysis !== null
                    && (int) $analysis->suggested_department_id === (int) $data['department_id'];
                $type = $matchesSuggestedDepartment && is_string($analysis->suggested_type)
                    ? RequestType::tryFrom($analysis->suggested_type)
                    : null;
                $priority = $matchesSuggestedDepartment && is_string($analysis->suggested_priority)
                    ? RequestPriority::tryFrom($analysis->suggested_priority)
                    : null;
                $categoryId = null;

                if ($matchesSuggestedDepartment && $analysis->suggested_category_id !== null) {
                    $categoryId = Category::query()
                        ->active()
                        ->whereKey($analysis->suggested_category_id)
                        ->where('department_id', $data['department_id'])
                        ->value('id');
                }

                $routingSource = $matchesSuggestedDepartment && $analysis->mode !== 'manual'
                    ? RoutingSource::AI
                    : RoutingSource::STUDENT_MANUAL;

                $serviceRequest = ServiceRequest::query()->forceCreate([
                    'student_id' => $student->id,
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'location' => $data['location'] ?? null,
                    'attachment_path' => $pendingUpload?->path,
                    'current_department_id' => $data['department_id'],
                    'department_assigned_at' => now(),
                    'redirect_count' => 0,
                    'status' => RequestStatus::NEW,
                    'routing_source' => $routingSource,
                    'type' => $type,
                    'priority' => $priority ?? RequestPriority::MEDIUM,
                    'category_id' => $categoryId,
                    'ai_suggested_department_id' => $analysis?->suggested_department_id,
                    'ai_summary' => $analysis?->summary,
                    'ai_result_id' => $analysis?->id,
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_payload_hash' => $payloadHash,
                ]);

                $event = RequestEvent::create([
                    'request_id' => $serviceRequest->id,
                    'event_type' => 'created',
                    'actor_id' => $student->id,
                    'is_internal' => false,
                ]);

                if (! $event->exists) {
                    throw new RuntimeException('The request created event could not be persisted.');
                }

                if ($analysis !== null) {
                    $analysis->outcome = 'submitted';

                    if (! $analysis->save()) {
                        throw new RuntimeException('The analysis outcome could not be persisted.');
                    }

                }

                if ($pendingUpload !== null) {
                    $pendingUpload->claimed_at = now();

                    if (! $pendingUpload->save()) {
                        throw new RuntimeException('The pending upload could not be claimed.');
                    }
                }

                if ($analysis !== null) {
                    Log::info('Analysis linked to service request.', [
                        'analysis_id' => $analysis->id,
                        'request_id' => $serviceRequest->id,
                        'student_id' => $student->id,
                        'rag_status' => $analysis->rag_status,
                        'outcome' => $analysis->outcome,
                    ]);
                }

                return $serviceRequest->load('currentDepartment');
            });
        } catch (QueryException $exception) {
            if ($idempotencyKey === null) {
                throw $exception;
            }

            $existingRequest = ServiceRequest::query()
                ->with('currentDepartment')
                ->where('student_id', $student->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingRequest === null) {
                throw $exception;
            }

            $this->ensureSamePayload($existingRequest, $payloadHash, $legacyPayloadHashes);

            return $existingRequest;
        }
    }

    /**
     * @param  array{title: string, description: string, location?: ?string, department_id: int|string, attachment_id?: ?string, analysis_id?: int|string|null}  $data
     */
    private function payloadHash(
        array $data,
        bool $includeAttachmentId = true,
        bool $includeAnalysisId = true,
    ): string {
        $payload = [
            'title' => trim($data['title']),
            'description' => trim($data['description']),
            'location' => isset($data['location']) ? trim($data['location']) : null,
            'department_id' => (int) $data['department_id'],
        ];

        if ($includeAttachmentId) {
            $payload['attachment_id'] = $data['attachment_id'] ?? null;
        }

        if ($includeAnalysisId) {
            $payload['analysis_id'] = isset($data['analysis_id']) ? (int) $data['analysis_id'] : null;
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function ensureSamePayload(
        ServiceRequest $existingRequest,
        ?string $payloadHash,
        array $legacyPayloadHashes = [],
    ): void {
        $existingHash = (string) $existingRequest->idempotency_payload_hash;
        $matchesLegacyPayload = false;

        foreach ($legacyPayloadHashes as $legacyPayloadHash) {
            if (hash_equals($existingHash, $legacyPayloadHash)) {
                $matchesLegacyPayload = true;

                break;
            }
        }

        if (
            $payloadHash === null
            || (
                ! hash_equals($existingHash, $payloadHash)
                && ! $matchesLegacyPayload
            )
        ) {
            throw new IdempotencyKeyReusedException;
        }
    }
}
