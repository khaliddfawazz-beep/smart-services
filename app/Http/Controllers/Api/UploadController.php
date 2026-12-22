<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreUploadRequest;
use App\Models\PendingUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @see https://laravel.com/docs/12.x/filesystem#file-uploads
 * @see https://laravel.com/docs/12.x/validation#validating-files
 */
class UploadController extends Controller
{
    public function store(StoreUploadRequest $request): JsonResponse
    {
        $image = $request->file('image');
        $mime = $image->getMimeType();
        $size = $image->getSize();

        if (! is_int($size)) {
            throw new RuntimeException('The uploaded image size could not be determined.');
        }

        $path = $image->store('', 'attachments');

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('The uploaded image could not be stored.');
        }

        $upload = DB::transaction(fn (): PendingUpload => PendingUpload::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'student_id' => $request->user()->id,
            'path' => $path,
            'mime' => $mime,
            'size' => $size,
            'expires_at' => now()->addDay(),
        ]));

        return response()->json([
            'upload' => [
                'id' => $upload->id,
                'mime' => $upload->mime,
                'size' => $upload->size,
                'expires_at' => $upload->expires_at->toISOString(),
            ],
        ], 201);
    }
}
