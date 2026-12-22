<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @see https://laravel.com/docs/12.x/migrations
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_sync_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('dify_document_id')->nullable();
            $table->string('last_hash', 64)->nullable();
            $table->string('last_batch_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('last_error')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique('department_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_sync_documents');
    }
};
