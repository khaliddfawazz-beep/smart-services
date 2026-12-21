<?php

namespace App\Http\Controllers\Api;

use App\Enums\RequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\IndexServiceRequestsRequest;
use App\Http\Requests\Api\StoreServiceRequestRequest;
use App\Http\Resources\ServiceRequestDetailResource;
use App\Http\Resources\ServiceRequestListResource;
use App\Http\Resources\ServiceRequestResource;
use App\Models\ServiceRequest;
use App\Services\CreateServiceRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * @see https://laravel.com/docs/12.x/eloquent-resources
 * @see https://laravel.com/docs/12.x/validation#form-request-validation
 */
class ServiceRequestController extends Controller
{
    public function index(IndexServiceRequestsRequest $request): AnonymousResourceCollection
    {
        $student = $request->user();
        Gate::forUser($student)->authorize('viewAny', ServiceRequest::class);

        $query = ServiceRequest::query()
            ->where('student_id', $student->id)
            ->whereIn('status', array_map(
                fn (RequestStatus $status): string => $status->value,
                RequestStatus::cases(),
            ))
            ->with('currentDepartment:id,slug,name');

        if ($request->validated('group') === 'active') {
            $query->whereIn('status', ['new', 'in_progress']);
        } elseif ($request->validated('group') === 'completed') {
            $query->whereIn('status', ['resolved', 'closed']);
        }

        return ServiceRequestListResource::collection(
            $query->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(15),
        );
    }

    public function show(HttpRequest $request, int $id): JsonResponse
    {
        $student = $request->user();
        $serviceRequest = ServiceRequest::query()
            ->where('student_id', $student->id)
            ->whereIn('status', array_map(
                fn (RequestStatus $status): string => $status->value,
                RequestStatus::cases(),
            ))
            ->with([
                'currentDepartment:id,slug,name',
                'suggestedDepartment:id,slug,name',
                'category:id,key,name_ar,name_en',
                'pendingUpload',
                'events' => fn ($query) => $query
                    ->where('is_internal', false)
                    ->whereIn('event_type', ['created', 'redirected', 'status_changed', 'note'])
                    ->orderBy('created_at')
                    ->orderBy('id'),
                'events.fromDepartment:id,slug,name',
                'events.toDepartment:id,slug,name',
            ])
            ->findOrFail($id);

        Gate::forUser($student)->authorize('view', $serviceRequest);

        return response()->json([
            'request' => (new ServiceRequestDetailResource($serviceRequest))->toArray($request),
        ]);
    }

    public function store(
        StoreServiceRequestRequest $request,
        CreateServiceRequest $createServiceRequest,
    ): JsonResponse {
        $serviceRequest = $createServiceRequest->handle(
            $request->user(),
            $request->validated(),
            $request->validated('idempotency_key'),
        );

        return response()->json([
            'request' => (new ServiceRequestResource($serviceRequest))->toArray($request),
        ], $serviceRequest->wasRecentlyCreated ? 201 : 200);
    }
}
