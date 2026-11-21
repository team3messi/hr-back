<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Go-live M4: the notification inbox / unread badge (polled by every open tab) and audit-log subject queries.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX notifications_inbox ON notifications (notifiable_id, created_at DESC, id DESC)');
        DB::statement('CREATE INDEX notifications_unread ON notifications (notifiable_id) WHERE read_at IS NULL');
        DB::statement('CREATE INDEX audit_logs_subject_time ON audit_logs (subject_type, subject_id, occurred_at DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS notifications_inbox');
        DB::statement('DROP INDEX IF EXISTS notifications_unread');
        DB::statement('DROP INDEX IF EXISTS audit_logs_subject_time');
    }
};
