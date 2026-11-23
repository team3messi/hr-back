<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Enums\ImportDisputeAction;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\CustodyRecords;
use Modules\Custody\Services\ImportDisputeAccess;
use Modules\Custody\Services\ImportDisputeNotifier;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * HR decides an imported-custody dispute (STORE_IMPORT_PLAN D4), all or nothing:
 *  - reject (note): the custody stands;
 *  - uphold (note) + close: each disputed record still open goes back to stock as "imported in error" (a good return
 *    through ReturnCustody, so the StockLedger and the clearance hooks run as for any return);
 *  - uphold (note) + transfer: each disputed record still open moves to the right holder through TransferCustody.
 * Records closed meanwhile are left alone (their line keeps `action: null`). The decider is re-checked under the lock;
 * the submitter and the holder are notified; audited.
 */
final readonly class DecideImportDispute
{
    public function __construct(
        private ImportDisputeAccess $access,
        private CustodyRecords $records,
        private ReturnCustody $return,
        private TransferCustody $transfer,
        private AuditLogger $audit,
        private ImportDisputeNotifier $notifier,
    ) {}

    /**
     * Rejects ($uphold null: the custody stands) or upholds with close / transfer ($to: the new holder, transfer only).
     *
     * @param  array{type: HolderType, id: string}|null  $to
     */
    public function handle(User $user, CustodyImportDispute $dispute, string $note, ?ImportDisputeAction $uphold, ?array $to = null): CustodyImportDispute
    {
        if ($uphold === null) {
            return $this->decide($user, $dispute, $note, ImportDisputeStatus::Rejected, fn (): array => []);
        }

        return $this->decide($user, $dispute, $note, ImportDisputeStatus::Upheld, fn (CustodyImportDispute $locked): array => $this->apply($locked, $user, $note, $uphold, $to));
    }

    /**
     * @param  array{type: HolderType, id: string}|null  $to
     * @return array<string, mixed> audit meta
     */
    private function apply(CustodyImportDispute $locked, User $user, string $note, ImportDisputeAction $action, ?array $to): array
    {
        $applied = [];

        foreach ($locked->lines as $line) {
            $record = CustodyRecord::query()->whereKey($line->custody_record_id)->lockForUpdate()->first();

            if (! $record instanceof CustodyRecord || ! $record->isOpen()) {
                continue;
            }

            if ($action === ImportDisputeAction::Close) {
                $this->return->handle($record, $user, $this->records->openQuantity($record), ReturnCondition::Good, __('custody.import_disputes.imported_in_error').' '.$note);
            } elseif ($to !== null) {
                $this->transfer->handle($record, $to['type'], $to['id'], null, $user, $note);
            }

            $line->forceFill(['action' => $action])->save();
            $applied[] = $record->id;
        }

        return ['action' => $action->value, 'custody_record_ids' => $applied, 'to' => $to === null ? null : ['type' => $to['type']->value, 'id' => $to['id']]];
    }

    /** @param  callable(CustodyImportDispute): array<string, mixed>  $apply */
    private function decide(User $user, CustodyImportDispute $dispute, string $note, ImportDisputeStatus $status, callable $apply): CustodyImportDispute
    {
        $decided = DB::transaction(function () use ($user, $dispute, $note, $status, $apply): CustodyImportDispute {
            $locked = CustodyImportDispute::query()->whereKey($dispute->id)->lockForUpdate()->firstOrFail();

            if (! $this->access->mayDecide($user, $locked)) {
                throw new AuthorizationException;
            }

            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['dispute' => __('custody.import_disputes.already_decided')]);
            }

            $meta = $apply($locked);

            $locked->forceFill(['status' => $status, 'decided_by_user_id' => $user->id, 'decided_at' => now(), 'decision_note' => $note])->save();

            $this->audit->record(
                $status === ImportDisputeStatus::Rejected ? AuditAction::CustodyImportDisputeRejected : AuditAction::CustodyImportDisputeUpheld,
                $locked,
                ['status' => ImportDisputeStatus::Pending->value],
                ['status' => $status->value, 'decision_note' => $note],
                ['store_import_id' => $locked->store_import_id, ...$meta],
            );

            return $locked;
        });

        $id = $decided->id;
        DB::afterCommit(fn () => $this->notifier->decided($id));

        return $decided;
    }
}
