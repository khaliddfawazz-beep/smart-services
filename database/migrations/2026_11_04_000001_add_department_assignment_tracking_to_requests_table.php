<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @see https://laravel.com/docs/12.x/migrations#modifying-columns
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requests', function (Blueprint $table): void {
            $table->timestamp('department_assigned_at')->useCurrent();
            $table->unsignedTinyInteger('redirect_count')->default(0);
        });

        DB::table('requests')
            ->select(['id', 'created_at'])
            ->orderBy('id')
            ->chunkById(200, function ($requests): void {
                foreach ($requests as $request) {
                    $redirects = DB::table('request_events')
                        ->where('request_id', $request->id)
                        ->where('event_type', 'redirected');
                    $redirectCount = (clone $redirects)->count();

                    if ($redirectCount > 255) {
                        throw new RuntimeException(
                            "Cannot backfill request [{$request->id}]: redirect count [{$redirectCount}] exceeds the unsigned tinyint maximum of 255."
                        );
                    }

                    $latestRedirectAt = (clone $redirects)
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->value('created_at');

                    DB::table('requests')
                        ->where('id', $request->id)
                        ->update([
                            'department_assigned_at' => $latestRedirectAt ?? $request->created_at,
                            'redirect_count' => $redirectCount,
                        ]);
                }
            });

        DB::table('requests')
            ->where('status', 'routed')
            ->update(['status' => 'new']);

        Schema::table('requests', function (Blueprint $table): void {
            $table->index(
                ['current_department_id', 'department_assigned_at'],
                'requests_current_department_department_assigned_at_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('requests', function (Blueprint $table): void {
            $table->dropIndex('requests_current_department_department_assigned_at_index');
            $table->dropColumn(['department_assigned_at', 'redirect_count']);
        });
    }
};
