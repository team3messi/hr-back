<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** V49: the file (Excel, Word or PDF) a count was filled from, kept as evidence beside the count. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_count_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inventory_count_id')->constrained('inventory_counts')->cascadeOnDelete();
            $table->foreignUuid('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('file_name', 255);
            $table->string('file_path', 255);
            $table->string('format', 8); // xlsx | docx | pdf
            $table->unsignedBigInteger('file_size');
            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('rows_matched')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_count_files');
    }
};
