<?php

namespace App\Http\Controllers\Api;

use App\Enums\RagStatus;
use App\Http\Controllers\Controller;
use App\Models\AiResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @see https://laravel.com/docs/12.x/controllers
 * @see https://laravel.com/docs/12.x/database#database-transactions
 */
class AnalysisController extends Controller
{
    public function solved(Request $request, int $id): Response
    {
        $studentId = (int) $request->user()->getAuthIdentifier();

        return DB::transaction(function () use ($id, $studentId): Response {
            $analysis = AiResult::query()
                ->where('student_id', $studentId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($analysis->outcome === 'solved') {
                return response()->noContent();
            }

            if ($analysis->outcome === 'submitted') {
                return response()->json([
                    'code' => 'analysis_already_submitted',
                    'message' => __('api.errors.analysis_already_submitted'),
                ], 409);
            }

            if ($analysis->rag_status !== RagStatus::ANSWERED->value) {
                return response()->json([
                    'code' => 'analysis_not_answered',
                    'message' => __('api.errors.analysis_not_answered'),
                ], 422);
            }

            $analysis->outcome = 'solved';

            if (! $analysis->save()) {
                throw new RuntimeException('The analysis outcome could not be persisted.');
            }

            Log::info('Student analysis outcome changed.', [
                'analysis_id' => $analysis->id,
                'student_id' => $studentId,
                'rag_status' => $analysis->rag_status,
                'outcome' => $analysis->outcome,
            ]);

            return response()->noContent();
        });
    }
}
