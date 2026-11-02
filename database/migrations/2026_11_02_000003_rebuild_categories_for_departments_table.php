<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @see https://laravel.com/docs/12.x/migrations#modifying-columns
 * @see https://laravel.com/docs/12.x/migrations#foreign-key-constraints
 */
return new class extends Migration
{
    public function up(): void
    {
        $categories = DB::table('categories')->orderBy('id')->get(['id', 'department_id', 'name']);
        $keys = [];

        foreach ($categories as $category) {
            if ($category->department_id === null) {
                throw new RuntimeException(
                    "Cannot require a department for category [{$category->id}]: department_id is NULL."
                );
            }

            $key = Str::slug($category->name);

            if ($key === '' || strlen($key) > 50) {
                throw new RuntimeException("Cannot create a valid key for category [{$category->id}].");
            }

            $uniqueKey = $category->department_id.':'.$key;

            if (isset($keys[$uniqueKey])) {
                throw new RuntimeException(
                    "Existing categories produce a duplicate department/key pair [{$category->department_id}, {$key}]."
                );
            }

            $keys[$uniqueKey] = true;
        }

        Schema::table('categories', function (Blueprint $table): void {
            $table->dropForeign(['department_id']);
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->renameColumn('name', 'name_en');
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->string('key', 50)->nullable();
            $table->string('name_ar')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        foreach ($categories as $category) {
            DB::table('categories')->where('id', $category->id)->update([
                'key' => Str::slug($category->name),
                'name_ar' => $category->name,
            ]);
        }

        Schema::table('categories', function (Blueprint $table): void {
            $table->unsignedBigInteger('department_id')->nullable(false)->change();
            $table->string('key', 50)->nullable(false)->change();
            $table->string('name_ar')->nullable(false)->change();
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->foreign('department_id')
                ->references('id')
                ->on('departments')
                ->restrictOnDelete();
            $table->unique(['department_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropUnique(['department_id', 'key']);
            $table->dropForeign(['department_id']);
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->unsignedBigInteger('department_id')->nullable()->change();
            $table->dropColumn(['key', 'name_ar', 'is_active', 'sort_order']);
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->renameColumn('name_en', 'name');
            $table->foreign('department_id')
                ->references('id')
                ->on('departments')
                ->nullOnDelete();
        });
    }
};
