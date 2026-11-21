<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The "my decisions" history (GET approvals/decisions) reads approval_events by actor, newest first.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX approval_events_actor_decisions ON approval_events (actor_user_id, occurred_at DESC, id DESC) WHERE type IN ('approved', 'rejected')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS approval_events_actor_decisions');
    }
};
