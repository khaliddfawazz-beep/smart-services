<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @see https://laravel.com/docs/12.x/validation#form-request-validation
 */
class IndexServiceRequestsRequest extends FormRequest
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
            'group' => ['sometimes', 'string', 'in:active,completed'],
        ];
    }
}
