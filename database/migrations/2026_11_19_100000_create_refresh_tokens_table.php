<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rotating refresh tokens (sent only in an HttpOnly; Secure; SameSite=Strict cookie).
     * Each login starts a "family"; every refresh rotates the token inside the family.
     * Re-use of an already-rotated token revokes the whole family (theft detection).
     */
    public function up(): void
    {
        Schema::create('refresh_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('family_id')->index();
            $table->string('token_hash', 64)->unique(); // sha256 of the plain token; the plain token is never stored
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('rotated_at')->nullable(); // set when replaced by a newer token in the family
            $table->timestamp('revoked_at')->nullable(); // logout, password change/reset, theft detection
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_tokens');
    }
};
