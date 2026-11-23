<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rooms (R10): the import engine serves two templates, the store workbook and the room inventory form. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_imports', function (Blueprint $table) {
            $table->string('template', 20)->default('store'); // store | rooms
        });
    }

    public function down(): void
    {
        Schema::table('store_imports', fn (Blueprint $table) => $table->dropColumn('template'));
    }
};
