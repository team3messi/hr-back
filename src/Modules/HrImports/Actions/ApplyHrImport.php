<?php

declare(strict_types=1);

namespace Modules\HrImports\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\HrImports\Enums\HrImportRowStatus;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\HrImports\Services\HrImportAccess;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * POST hr-imports/{id}/confirm: ALL OR NOTHING. Under the import's lock the kind re-validates every row against the
 * current data with the uploader's choices; a row in error or still needing a choice → 422 (errors keyed `rows.<n>`)
 * and nothing is written but the refreshed preview. Otherwise the `ok` rows go through the single endpoints' actions
 * in one transaction (any failure rolls everything back), the import becomes `applied`, its file is deleted after
 * commit and the apply is audited with counts only. Returns the new accounts' one-time details (never stored).
 */
final readonly class ApplyHrImport
{
    public function __construct(
        private BuildHrImportPreview $preview,
        private HrImportAccess $access,
        private AuditLogger $audit,
    ) {}

    /** @return array{import: HrImport, accounts: list<array<string, string>>} */
    public function handle(HrImport $import, User $actor): array
    {
        /** @var list<HrImportRow> $blocking */
        $blocking = [];

        $result = DB::transaction(function () use ($import, $actor, &$blocking): ?array {
            $locked = HrImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            $this->access->open($locked);

            $rows = $this->preview->revalidate($locked);
            $blocking = array_values(array_filter($rows, fn (HrImportRow $r): bool => in_array($r->status, [HrImportRowStatus::Error, HrImportRowStatus::NeedsChoice], true)));

            if ($blocking !== []) {
                return null; // commit the refreshed preview only
            }

            return DB::transaction(function () use ($locked, $rows, $actor): array {
                $ok = array_values(array_filter($rows, fn (HrImportRow $r): bool => $r->status === HrImportRowStatus::Ok));
                $accounts = app($locked->kind->handler())->apply($locked, $ok, $actor);

                $path = $locked->file_path;
                $locked->forceFill(['status' => HrImportStatus::Applied, 'applied_at' => now(), 'file_path' => null])->save();
                $this->audit->record(AuditAction::HrImportApplied, $locked, meta: [
                    'kind' => $locked->kind->value,
                    'file_name' => $locked->file_name,
                    'rows_total' => count($rows),
                    'rows_applied' => count($ok),
                    'rows_skipped' => count($rows) - count($ok),
                ], actorUserId: $actor->id);

                // FR-HI4: the parsed rows (salaries, emails, phones) go with the file; the summary stays.
                HrImportRow::query()->where('hr_import_id', $locked->id)->delete();

                if ($path !== null) {
                    DB::afterCommit(fn (): bool => Storage::disk('local')->delete($path));
                }

                return ['import' => $locked, 'accounts' => $accounts];
            });
        });

        if ($result === null) {
            $errors = [];

            foreach ($blocking as $row) {
                $errors['rows.'.$row->row] = array_map(fn (array $m): string => $m['message'], $row->messages ?? [['message' => __('hr_import.row_blocked')]]);
            }

            throw ValidationException::withMessages($errors);
        }

        return $result;
    }
}
