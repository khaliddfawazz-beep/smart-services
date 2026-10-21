<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title');
            $table->text('description');
            $table->string('location')->nullable();
            $table->string('attachment_path')->nullable();
            $table->enum('type', ['issue', 'service_request', 'inquiry']);
            $table->string('category')->nullable();
            $table->enum('priority', ['low', 'medium', 'high'])->default('medium');
            $table->enum('status', ['new', 'routed', 'in_progress', 'resolved', 'closed', 'redirected'])->default('new');
            $table->foreignId('ai_suggested_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('current_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->text('ai_summary')->nullable();
            $table->decimal('ai_confidence', 5, 2)->nullable();
            $table->enum('routing_source', ['ai', 'student_manual', 'head_redirect'])->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('requests');
    }
};