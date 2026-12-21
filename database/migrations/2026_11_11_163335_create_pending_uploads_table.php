<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @see https://laravel.com/docs/12.x/migrations#creating-tables
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('student_id')->constrained('users')->restrictOnDelete();
            $table->string('path')->unique();
            $table->string('mime');
            $table->unsignedInteger('size');
            $table->timestamp('expires_at');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();

            $table->index(['claimed_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_uploads');
    }
};
