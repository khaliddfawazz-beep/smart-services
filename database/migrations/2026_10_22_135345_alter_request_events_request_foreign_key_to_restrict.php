<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('request_events', function (Blueprint $table) {
            $table->dropForeign(['request_id']);
            $table->foreign('request_id', 'request_events_request_id_foreign')
                ->references('id')
                ->on('requests')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('request_events', function (Blueprint $table) {
            $table->dropForeign(['request_id']);
            $table->foreign('request_id', 'request_events_request_id_foreign')
                ->references('id')
                ->on('requests')
                ->cascadeOnDelete();
        });
    }
};
