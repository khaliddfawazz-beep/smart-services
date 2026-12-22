<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AnalyzeServiceRequestRequest;
use App\Services\AnalyzeServiceRequest;
use Illuminate\Http\JsonResponse;

/**
 * @see https://laravel.com/docs/12.x/controllers
 */
class AnalyzeServiceRequestController extends Controller
{
    public function store(
        AnalyzeServiceRequestRequest $request,
        AnalyzeServiceRequest $analyzer,
    ): JsonResponse {
        return response()->json([
            'analysis' => $analyzer->analyze(
                $request->validated(),
                (int) $request->user()->getAuthIdentifier(),
                (string) $request->attributes->get('api_locale', 'ar'),
            ),
        ]);
    }
}
