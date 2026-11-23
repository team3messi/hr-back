<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Custody\Models\CustodyImportDisputeLine;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\ImportDisputeNotifier;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;

/**
 * A recipient disputes chosen lines of their import summary (STORE_IMPORT_PLAN D3): only OPEN custody that the import
 * opened in their name (their own, or their department's when they head it), within 14 days of the import, one dispute
 * per summary (import + holder). Anything else is one generic 422 on `custody_record_ids` (never confirms someone
 * else's custody). Audited; the deciders are notified.
 */
final readonly class SubmitImportDispute
{
    public const int WINDOW_DAYS = 14;

    public function __construct(private AuditLogger $audit, private ImportDisputeNotifier $notifier) {}

    /** @param  list<string>  $recordIds canonical uuids */
    public function handle(User $user, string $importId, array $recordIds, string $reason): CustodyImportDispute
    {
        $dispute = DB::transaction(function () use ($user, $importId, $recordIds, $reason): CustodyImportDispute {
            // Serializes the disputes of one import (one per summary).
            $import = StoreImport::query()->whereKey($importId)->lockForUpdate()->first();
            $appliedAt = $import instanceof StoreImport && $import->status === StoreImportStatus::Applied ? $import->applied_at : null;

            if ($appliedAt === null) {
                throw ValidationException::withMessages(['import_id' => __('custody.import_disputes.import_unknown')]);
            }

            if (now()->greaterThan($appliedAt->copy()->addDays(self::WINDOW_DAYS))) {
                throw ValidationException::withMessages(['import_id' => __('custody.import_disputes.window_closed', ['days' => self::WINDOW_DAYS])]);
            }

            $records = CustodyRecord::query()->whereIn('custody_records.id', $recordIds)->lockForUpdate()
                ->where('custody_records.status', CustodyStatus::Open)
                ->whereHas('handoverLine.handover', fn ($q) => $q->where('store_import_id', $importId))
                ->get();
            $holder = $this->holder($user, $records);

            if ($records->count() !== count($recordIds) || $holder === null) {
                throw ValidationException::withMessages(['custody_record_ids' => __('custody.import_disputes.not_your_import')]);
            }

            $exists = CustodyImportDispute::query()->where('store_import_id', $importId)
                ->where($holder['type'] === HolderType::Employee ? 'employee_id' : 'department_id', $holder['id'])->exists();

            if ($exists) {
                throw ValidationException::withMessages(['import_id' => __('custody.import_disputes.already_disputed')]);
            }

            $dispute = CustodyImportDispute::query()->create([
                'store_import_id' => $importId,
                'submitted_by_user_id' => $user->id,
                'employee_id' => $holder['type'] === HolderType::Employee ? $holder['id'] : null,
                'department_id' => $holder['type'] === HolderType::Department ? $holder['id'] : null,
                'reason' => $reason,
                'status' => ImportDisputeStatus::Pending,
            ]);

            foreach ($records as $record) {
                CustodyImportDisputeLine::query()->create(['dispute_id' => $dispute->id, 'custody_record_id' => $record->id]);
            }

            $this->audit->record(AuditAction::CustodyImportDisputed, $dispute, new: ['reason' => $reason], meta: [
                'store_import_id' => $importId,
                'custody_record_ids' => $records->modelKeys(),
            ]);

            return $dispute;
        });

        $id = $dispute->id;
        DB::afterCommit(fn () => $this->notifier->submitted($id));

        return $dispute;
    }

    /**
     * The one holder of all the records, when the user received that summary: their own personal custody, or the
     * shared custody of a department they head (the summary went to the department head, D3).
     *
     * @param  iterable<CustodyRecord>  $records
     * @return array{type: HolderType, id: string}|null
     */
    private function holder(User $user, iterable $records): ?array
    {
        $holders = [];

        foreach ($records as $record) {
            $id = $record->holder_type === HolderType::Employee ? $record->holder_employee_id : $record->holder_department_id;

            if ($id === null) {
                return null;
            }

            $holders[$record->holder_type->value.':'.$id] = ['type' => $record->holder_type, 'id' => $id];
        }

        if (count($holders) !== 1) {
            return null;
        }

        $holder = array_values($holders)[0];

        if ($holder['type'] === HolderType::Employee) {
            return OwnRecordGuard::isOwn($user, $holder['id']) ? $holder : null;
        }

        $department = Department::query()->find($holder['id']);

        return $department instanceof Department && OwnRecordGuard::isOwn($user, $department->manager_employee_id) ? $holder : null;
    }
}
