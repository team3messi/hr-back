<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Complaints\Actions\Attachments\UploadComplaintAttachment;
use Modules\Complaints\Services\ComplaintCrypt;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * H-22, one-off: moves complaint data encrypted with APP_KEY (before the dedicated key) to the dedicated complaints
 * key: complaints.subject / description / closing_note, complaint_messages.body, complaint_attachments.original_name and
 * every attachment file. Idempotent: values that already open with the dedicated key are left alone. Runs in one
 * transaction with the append-only / guard triggers disabled for these value-only rewrites (a schema-level maintenance
 * step, like a migration). Audited with counts only (complaints never enter the audit log by subject).
 */
final readonly class ReencryptComplaintData
{
    /** @var array<string, list<string>> */
    private const array COLUMNS = [
        'complaints' => ['subject', 'description', 'closing_note'],
        'complaint_messages' => ['body'],
        'complaint_attachments' => ['original_name'],
    ];

    /** @var array<string, list<string>> triggers that block value rewrites */
    private const array TRIGGERS = [
        'complaints' => ['complaints_guard'],
        'complaint_messages' => ['complaint_messages_append_only'],
        'complaint_attachments' => ['complaint_attachments_append_only'],
    ];

    public function __construct(
        private ComplaintCrypt $crypt,
        private AuditLogger $audit,
    ) {}

    /** @return array{values: int, files: int, skipped: int, unreadable: int} */
    public function handle(?string $actorUserId = null): array
    {
        $counts = ['values' => 0, 'files' => 0, 'skipped' => 0, 'unreadable' => 0];

        DB::transaction(function () use (&$counts): void {
            foreach (self::COLUMNS as $table => $columns) {
                foreach (self::TRIGGERS[$table] as $trigger) {
                    DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$trigger}");
                }

                foreach (DB::table($table)->select(['id', ...$columns])->orderBy('id')->cursor() as $row) {
                    $changes = [];

                    foreach ($columns as $column) {
                        $value = $row->{$column} ?? null;

                        if (! is_string($value)) {
                            continue;
                        }

                        $moved = $this->move($value);

                        if ($moved === null) {
                            $counts['skipped']++;
                        } elseif ($moved === false) {
                            $counts['unreadable']++;
                        } else {
                            $changes[$column] = $moved;
                            $counts['values']++;
                        }
                    }

                    if ($changes !== []) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                    }
                }

                foreach (self::TRIGGERS[$table] as $trigger) {
                    DB::statement("ALTER TABLE {$table} ENABLE TRIGGER {$trigger}");
                }
            }
        });

        $disk = Storage::disk(UploadComplaintAttachment::DISK);

        foreach (DB::table('complaint_attachments')->pluck('path') as $path) {
            if (! is_string($path)) {
                continue;
            }

            $stored = $disk->get($path);

            if (! is_string($stored)) {
                $counts['unreadable']++;

                continue;
            }

            $moved = $this->move($stored);

            if ($moved === null) {
                $counts['skipped']++;
            } elseif ($moved === false) {
                $counts['unreadable']++;
            } else {
                $disk->put($path, $moved);
                $counts['files']++;
            }
        }

        $this->audit->record(AuditAction::Updated, null, null, null, ['operation' => 'complaints_reencrypted', ...$counts], $actorUserId);

        return $counts;
    }

    /** null = already on the dedicated key; false = opens with neither key; string = the re-encrypted payload */
    private function move(string $payload): string|false|null
    {
        try {
            $this->crypt->decryptString($payload);

            return null;
        } catch (DecryptException) {
            // not the dedicated key: try APP_KEY below
        }

        try {
            return $this->crypt->encryptString(Crypt::decryptString($payload));
        } catch (DecryptException) {
            return false;
        }
    }
}
