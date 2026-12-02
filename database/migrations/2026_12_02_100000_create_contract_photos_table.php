<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The scanned pages / photos of a contract (several per contract). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('contract_id')->constrained('contracts')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('file_path');
            $table->string('file_original_name');
            $table->timestamps();

            $table->unique(['contract_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_photos');
    }
};
