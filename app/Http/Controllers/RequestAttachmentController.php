<?php

namespace App\Http\Controllers;

use App\Models\ServiceRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @see https://laravel.com/docs/12.x/responses#streamed-responses
 * @see https://laravel.com/docs/12.x/authorization#via-the-gate-facade
 */
class RequestAttachmentController extends Controller
{
    public function showForStudent(Request $request, int $id): StreamedResponse
    {
        $student = $request->user();
        $serviceRequest = ServiceRequest::query()
            ->where('student_id', $student->id)
            ->with('pendingUpload')
            ->findOrFail($id);

        Gate::forUser($student)->authorize('view', $serviceRequest);

        return $this->stream($serviceRequest);
    }

    public function showForDepartmentHead(Request $request, int $id): StreamedResponse
    {
        $serviceRequest = ServiceRequest::query()
            ->with('pendingUpload')
            ->findOrFail($id);

        Gate::authorize('viewAttachment', $serviceRequest);

        return $this->stream($serviceRequest, $request->boolean('download'));
    }

    private function stream(ServiceRequest $serviceRequest, bool $download = false): StreamedResponse
    {
        $upload = $serviceRequest->pendingUpload;

        abort_if($serviceRequest->attachment_path === null || $upload === null, 404);

        $disk = Storage::disk('attachments');

        abort_unless($disk->exists($upload->path), 404);

        $stream = $disk->readStream($upload->path);

        abort_unless(is_resource($stream), 404);

        $headers = [
            'Content-Type' => $upload->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private',
        ];

        if ($download) {
            $headers['Content-Disposition'] = 'attachment; filename="'.$this->safeFilename($upload->path).'"';
        }

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, Response::HTTP_OK, $headers);
    }

    private function safeFilename(string $path): string
    {
        return str_replace(['"', '\\', "\r", "\n"], '', basename($path));
    }
}
