<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @see https://laravel.com/docs/12.x/migrations#modifying-columns
 */
return new class extends Migration
{
    public function up(): void
    {
        $departments = DB::table('departments')->orderBy('id')->get(['id', 'name']);
        $slugs = [];

        foreach ($departments as $department) {
            $slug = match ($department->name) {
                'IT Support' => 'it_support',
                'Maintenance & Facilities' => 'maintenance_facilities',
                'Student Affairs' => 'student_affairs',
                default => Str::slug($department->name, '_'),
            };

            if ($slug === '' || strlen($slug) > 50) {
                throw new RuntimeException("Cannot create a valid department slug for [{$department->name}].");
            }

            if (isset($slugs[$slug])) {
                throw new RuntimeException("Department names produce a duplicate slug [{$slug}].");
            }

            $slugs[$slug] = true;
        }

        Schema::table('departments', function (Blueprint $table): void {
            $table->string('slug', 50)->nullable();
            $table->text('description')->nullable();
        });

        foreach ($departments as $department) {
            $slug = match ($department->name) {
                'IT Support' => 'it_support',
                'Maintenance & Facilities' => 'maintenance_facilities',
                'Student Affairs' => 'student_affairs',
                default => Str::slug($department->name, '_'),
            };

            DB::table('departments')->where('id', $department->id)->update(['slug' => $slug]);
        }

        Schema::table('departments', function (Blueprint $table): void {
            $table->string('slug', 50)->nullable(false)->change();
            $table->unique('slug');
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table): void {
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'description']);
        });
    }
};
