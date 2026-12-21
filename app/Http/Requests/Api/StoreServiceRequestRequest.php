<?php

namespace App\Http\Requests\Api;

use App\Models\AiResult;
use App\Models\ServiceRequest;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @see https://laravel.com/docs/12.x/validation#form-request-validation
 */
class StoreServiceRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'idempotency_key' => ['nullable', 'uuid'],
            'attachment_id' => ['nullable', 'uuid'],
            'analysis_id' => [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || filter_var($value, FILTER_VALIDATE_INT) === false) {
                        return;
                    }

                    $studentId = $this->user()?->getAuthIdentifier();
                    $analysis = AiResult::query()->find($value);

                    if (
                        $studentId === null
                        || $analysis === null
                        || (int) $analysis->student_id !== (int) $studentId
                    ) {
                        $fail(__('api.validation.invalid_analysis'));

                        return;
                    }

                    $idempotencyKey = $this->input('idempotency_key');
                    if (is_string($idempotencyKey) && ServiceRequest::query()
                        ->where('student_id', $studentId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->where('ai_result_id', $analysis->id)
                        ->exists()) {
                        return;
                    }

                    $linkExpiresAt = now()->subHours((int) config('ai.analyze.link_ttl_hours', 24));

                    if (
                        $analysis->outcome !== null
                        || $analysis->ticket()->exists()
                        || $analysis->created_at->lt($linkExpiresAt)
                    ) {
                        $fail(__('api.validation.invalid_analysis'));
                    }
                },
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];

        foreach (['title', 'description', 'location', 'department_id', 'attachment_id', 'analysis_id'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $values[$field] = trim($value);
            }
        }

        $idempotencyKey = $this->header('Idempotency-Key');
        $values['idempotency_key'] = is_string($idempotencyKey) ? trim($idempotencyKey) : null;

        $this->merge($values);
    }
}
