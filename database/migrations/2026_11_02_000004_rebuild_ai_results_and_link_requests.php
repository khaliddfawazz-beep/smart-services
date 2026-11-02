<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @see https://laravel.com/docs/12.x/migrations#foreign-key-constraints
 * @see https://laravel.com/docs/12.x/migrations#modifying-columns
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicateRequestIds = DB::table('ai_results')
            ->select('service_request_id')
            ->groupBy('service_request_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('service_request_id');

        if ($duplicateRequestIds->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot link legacy AI results: multiple analyses reference the same request.'
            );
        }

        $legacyResults = DB::table('ai_results')
            ->leftJoin('requests', 'requests.id', '=', 'ai_results.service_request_id')
            ->orderBy('ai_results.id')
            ->get([
                'ai_results.id',
                'ai_results.service_request_id',
                'requests.id as request_id',
                'requests.user_id as student_id',
            ]);

        foreach ($legacyResults as $legacyResult) {
            if ($legacyResult->request_id === null || $legacyResult->student_id === null) {
                throw new RuntimeException(
                    "Cannot migrate AI result [{$legacyResult->id}]: its request or student is missing."
                );
            }
        }

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->dropForeign(['service_request_id']);
            $table->foreignId('student_id')->nullable();
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 20)->nullable();
            $table->string('status', 30)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('tokens_input')->nullable();
            $table->unsignedInteger('tokens_output')->nullable();
            $table->string('suggested_type', 30)->nullable();
            $table->string('suggested_priority', 20)->nullable();
            $table->foreignId('suggested_category_id')->nullable();
            $table->foreignId('suggested_department_id')->nullable();
            $table->text('summary')->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->string('rag_status', 30)->nullable();
            $table->text('rag_answer')->nullable();
            $table->json('rag_sources')->nullable();
            $table->string('outcome', 30)->nullable();
            $table->json('raw_response')->nullable()->change();
        });

        foreach ($legacyResults as $legacyResult) {
            DB::table('ai_results')
                ->where('id', $legacyResult->id)
                ->update([
                    'student_id' => $legacyResult->student_id,
                    'status' => 'success',
                ]);
        }

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->unsignedBigInteger('student_id')->nullable(false)->change();
            $table->string('status', 30)->nullable(false)->change();
        });

        Schema::table('requests', function (Blueprint $table): void {
            $table->foreignId('ai_result_id')->nullable();
        });

        foreach ($legacyResults as $legacyResult) {
            DB::table('requests')
                ->where('id', $legacyResult->request_id)
                ->update(['ai_result_id' => $legacyResult->id]);
        }

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->index(['student_id', 'created_at'], 'ai_results_student_id_created_at_index');
            $table->index('suggested_department_id', 'ai_results_suggested_department_id_index');
            $table->index('status', 'ai_results_status_index');
            $table->foreign('student_id')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('suggested_category_id')
                ->references('id')
                ->on('categories')
                ->restrictOnDelete();
            $table->foreign('suggested_department_id')
                ->references('id')
                ->on('departments')
                ->restrictOnDelete();
        });

        Schema::table('requests', function (Blueprint $table): void {
            $table->foreign('ai_result_id')
                ->references('id')
                ->on('ai_results')
                ->restrictOnDelete();
            $table->unique('ai_result_id');
        });

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->dropColumn('service_request_id');
        });
    }

    public function down(): void
    {
        $unrepresentableResultIds = DB::table('ai_results')
            ->leftJoin('requests', 'requests.ai_result_id', '=', 'ai_results.id')
            ->where(function ($query): void {
                $query->whereNull('requests.id')
                    ->orWhereNull('ai_results.raw_response');
            })
            ->distinct()
            ->pluck('ai_results.id');

        if ($unrepresentableResultIds->isNotEmpty()) {
            // The legacy schema requires every analysis to belong to a ticket and have a raw response.
            DB::table('requests')
                ->whereIn('ai_result_id', $unrepresentableResultIds)
                ->update(['ai_result_id' => null]);
            DB::table('ai_results')->whereIn('id', $unrepresentableResultIds)->delete();
        }

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->foreignId('service_request_id')->nullable();
        });

        DB::table('ai_results')
            ->join('requests', 'requests.ai_result_id', '=', 'ai_results.id')
            ->update(['ai_results.service_request_id' => DB::raw('requests.id')]);

        Schema::table('requests', function (Blueprint $table): void {
            $table->dropForeign(['ai_result_id']);
            $table->dropUnique(['ai_result_id']);
            $table->dropColumn('ai_result_id');
        });

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->dropForeign(['student_id']);
            $table->dropForeign(['suggested_category_id']);
            $table->dropForeign(['suggested_department_id']);
            $table->dropIndex('ai_results_student_id_created_at_index');
            $table->dropIndex('ai_results_suggested_department_id_index');
            $table->dropIndex('ai_results_status_index');
            $table->unsignedBigInteger('service_request_id')->nullable(false)->change();
            $table->json('raw_response')->nullable(false)->change();
            $table->dropColumn([
                'student_id',
                'model',
                'prompt_version',
                'status',
                'error_message',
                'latency_ms',
                'tokens_input',
                'tokens_output',
                'suggested_type',
                'suggested_priority',
                'suggested_category_id',
                'suggested_department_id',
                'summary',
                'confidence',
                'rag_status',
                'rag_answer',
                'rag_sources',
                'outcome',
            ]);
        });

        Schema::table('ai_results', function (Blueprint $table): void {
            $table->foreign('service_request_id')
                ->references('id')
                ->on('requests')
                ->cascadeOnDelete();
        });
    }
};
