<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @see https://laravel.com/docs/12.x/validation#form-request-validation
 */
class UpdateUserProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $fullName = $this->input('full_name');

        if (is_string($fullName)) {
            $this->merge(['full_name' => trim($fullName)]);
        }
    }
}
