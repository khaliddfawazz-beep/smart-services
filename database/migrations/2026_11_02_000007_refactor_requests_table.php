<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @see https://laravel.com/docs/12.x/migrations#modifying-columns
 * @see https://laravel.com/docs/12.x/migrations#foreign-key-constraints
 */
return new class extends Migration
{
    public function up(): void
    {
        $requests = DB::table('requests')
            ->orderBy('id')
            ->get([
                'id',
                'user_id',
                'current_department_id',
                'category',
                'status',
                'type',
                'priority',
                'routing_source',
            ]);
        $categoryIds = [];

        foreach ($requests as $request) {
            if ($request->current_department_id === null) {
                throw new RuntimeException(
                    "Cannot require a current department for request [{$request->id}]: current_department_id is NULL."
                );
            }

            if ($request->category === null) {
                continue;
            }

            $matchingCategories = DB::table('categories')
                ->where('department_id', $request->current_department_id)
                ->where('is_active', true)
                ->where(function ($query) use ($request): void {
                    $query->where('key', $request->category)
                        ->orWhere('name_en', $request->category)
                        ->orWhere('name_ar', $request->category);
                })
                ->pluck('id');

            if ($matchingCategories->count() !== 1) {
                throw new RuntimeException(
                    "Cannot map request [{$request->id}] category [{$request->category}] to one active category in its current department."
                );
            }

            $categoryIds[$request->id] = $matchingCategories->sole();
        }

        DB::table('requests')->where('status', 'redirected')->update(['status' => 'routed']);

        Schema::table('requests', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['current_department_id']);
            $table->dropForeign(['ai_suggested_department_id']);
        });

        Schema::table('requests', function (Blueprint $table): void {
            $table->renameColumn('user_id', 'student_id');
            $table->string('type', 30)->nullable()->change();
            $table->string('priority', 20)->default('medium')->change();
            $table->string('status', 30)->default('new')->change();
            $table->string('routing_source', 30)->nullable()->change();
            $table->unsignedBigInteger('current_department_id')->nullable(false)->change();
            $table->foreignId('category_id')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
        });

        foreach ($categoryIds as $requestId => $categoryId) {
            DB::table('requests')->where('id', $requestId)->update(['category_id' => $categoryId]);
        }

        Schema::table('requests', function (Blueprint $table): void {
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('current_department_id')->references('id')->on('departments')->restrictOnDelete();
            $table->foreign('ai_suggested_department_id')->references('id')->on('departments')->restrictOnDelete();
            $table->foreign('category_id')->references('id')->on('categories')->restrictOnDelete();
            $table->unique(['student_id', 'idempotency_key']);
            $table->index(
                ['current_department_id', 'status', 'created_at'],
                'requests_current_department_status_created_at_index',
            );
            $table->index(['student_id', 'created_at'], 'requests_student_id_created_at_index');
        });

        Schema::table('requests', function (Blueprint $table): void {
            $table->dropColumn(['category', 'ai_confidence']);
        });
    }

    public function down(): void
    {
        Schema::table('requests', function (Blueprint $table): void {
            $table->string('category')->nullable();
            $table->decimal('ai_confidence', 5, 2)->nullable();
        });

        DB::table('requests')
            ->join('categories', 'categories.id', '=', 'requests.category_id')
            ->update(['requests.category' => DB::raw('categories.name_en')]);

        Schema::table('requests', function (Blueprint $table): void {
            $table->dropUnique(['student_id', 'idempotency_key']);
            $table->dropIndex('requests_current_department_status_created_at_index');
            $table->dropIndex('requests_student_id_created_at_index');
            $table->dropForeign(['student_id']);
            $table->dropForeign(['current_department_id']);
            $table->dropForeign(['ai_suggested_department_id']);
            $table->dropForeign(['category_id']);
            $table->dropColumn(['category_id', 'idempotency_key', 'resolved_at', 'closed_at']);
        });

        Schema::table('requests', function (Blueprint $table): void {
            $table->renameColumn('student_id', 'user_id');
            $table->enum('type', ['issue', 'service_request', 'inquiry'])->nullable()->change();
            $table->enum('priority', ['low', 'medium', 'high'])->default('medium')->change();
            $table->enum('status', ['new', 'routed', 'in_progress', 'resolved', 'closed', 'redirected'])
                ->default('new')
                ->change();
            $table->enum('routing_source', ['ai', 'student_manual', 'head_redirect'])->nullable()->change();
            $table->unsignedBigInteger('current_department_id')->nullable()->change();
        });

        Schema::table('requests', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('current_department_id')->references('id')->on('departments')->nullOnDelete();
            $table->foreign('ai_suggested_department_id')->references('id')->on('departments')->nullOnDelete();
        });
    }
};
