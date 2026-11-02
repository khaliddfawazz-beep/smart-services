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
        $longestEventType = DB::table('request_events')
            ->selectRaw('MAX(LENGTH(event_type)) as max_length')
            ->value('max_length');

        if ($longestEventType !== null && $longestEventType > 50) {
            throw new RuntimeException(
                "Cannot limit request_events.event_type to 50 characters: found a value of length [{$longestEventType}]."
            );
        }

        Schema::table('request_events', function (Blueprint $table): void {
            $table->json('metadata')->nullable();
            $table->string('event_type', 50)->change();
            $table->index(['request_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('request_events', function (Blueprint $table): void {
            $table->dropIndex(['request_id', 'created_at']);
            $table->dropColumn('metadata');
            $table->string('event_type')->change();
        });
    }
};
