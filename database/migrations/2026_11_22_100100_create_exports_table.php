<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 exports (owner, 2026-11-22): every export is queued (Q4); its file lives on the private disk and is deleted
 * after 24 h (Q5), the row is kept (status expired). Rows never hold exported data; filters are the validated list filters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('list_key', 64);
            $table->string('format', 8);
            $table->jsonb('filters')->default('{}');
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('row_count')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });

        DB::statement("ALTER TABLE exports ADD CONSTRAINT exports_format CHECK (format IN ('xlsx', 'pdf'))");
        DB::statement("ALTER TABLE exports ADD CONSTRAINT exports_status CHECK (status IN ('queued', 'running', 'done', 'failed', 'expired'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('exports');
    }
};
