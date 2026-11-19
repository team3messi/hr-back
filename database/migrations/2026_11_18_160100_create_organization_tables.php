<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('parent_id')->nullable();
            // FK to employees is added in the employees migration (circular reference).
            $table->uuid('manager_employee_id')->nullable()->index();
            $table->string('code', 32)->unique();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index('parent_id');
        });

        // Self-reference is added after the table (and its primary key) exists.
        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('departments')->restrictOnDelete();
        });

        Schema::create('job_titles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name_ar')->unique();
            $table->string('name_en')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_titles');
        Schema::dropIfExists('departments');
    }
};
