<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// K3/C2: Administration's one-time decision on a DAMAGED return (repaired → back to stock, or written off).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custody_returns', function (Blueprint $table) {
            $table->string('decision', 16)->nullable()->after('condition'); // repaired | written_off (damaged returns only)
            $table->foreignUuid('decided_by_user_id')->nullable()->after('decision')->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable()->after('decided_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('custody_returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by_user_id');
            $table->dropColumn(['decision', 'decided_at']);
        });
    }
};
