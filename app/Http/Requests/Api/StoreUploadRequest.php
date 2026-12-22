<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @see https://laravel.com/docs/12.x/validation#validating-files
 */
class StoreUploadRequest extends FormRequest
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
            'image' => ['required', 'file', 'image', 'max:5120', 'mimetypes:image/jpeg,image/png,image/webp'],
        ];
    }
}
