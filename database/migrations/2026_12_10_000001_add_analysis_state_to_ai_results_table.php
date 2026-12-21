<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @see https://laravel.com/docs/12.x/migrations#modifying-columns
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_results', function (Blueprint $table): void {
            $table->boolean('safety_risk')->default(false);
            $table->boolean('needs_manual_department')->default(false);
            $table->string('mode', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_results', function (Blueprint $table): void {
            $table->dropColumn([
                'safety_risk',
                'needs_manual_department',
                'mode',
            ]);
        });
    }
};
