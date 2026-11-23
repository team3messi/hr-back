<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Custody\Models\CustodyImportDispute;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Who sees and who decides an imported-custody dispute (STORE_IMPORT_PLAN D4, H-04):
 *  - deciders: active holders of `custody.import_disputes.decide`, never the importer of the disputed rows, never the
 *    submitter nor the holder; when no such member exists, the CEO / Deputy CEO (the documented fallback);
 *  - viewers: the deciders' permission (all disputes), the submitter, the holder employee, the one who decided, and the
 *    CEO / Deputy only while they are the fallback deciders. Everyone else: 404.
 */
final class ImportDisputeAccess
{
    public function mayView(User $user, CustodyImportDispute $dispute): bool
    {
        return $user->can(Permission::CustodyImportDisputesDecide->value)
            || $this->isParty($user, $dispute)
            || OwnRecordGuard::same($dispute->decided_by_user_id, $user->id)
            || ($this->isExecutive($user) && $this->mayDecide($user, $dispute));
    }

    /** May $user decide $dispute (ignoring its state)? */
    public function mayDecide(User $user, CustodyImportDispute $dispute): bool
    {
        if (! $user->is_active || $this->isExcluded($user, $dispute)) {
            return false;
        }

        if ($user->can(Permission::CustodyImportDisputesDecide->value)) {
            return true;
        }

        return $this->isExecutive($user) && $this->deciders($dispute, executives: false)->isEmpty();
    }

    /**
     * The users who may decide $dispute: the eligible HR members, else (with $executives) the CEO / Deputy.
     *
     * @return Collection<int, User>
     */
    public function deciders(CustodyImportDispute $dispute, bool $executives = true): Collection
    {
        $hr = User::query()->permission(Permission::CustodyImportDisputesDecide->value)->where('is_active', true)->get()
            ->reject(fn (User $u): bool => $this->isExcluded($u, $dispute))->values();

        if ($hr->isNotEmpty() || ! $executives) {
            return $hr;
        }

        return User::query()->role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get()
            ->reject(fn (User $u): bool => $this->isExcluded($u, $dispute))->values();
    }

    /**
     * The disputes $user may see, scoped FIRST (filters only narrow afterwards).
     *
     * @param  Builder<CustodyImportDispute>  $query
     * @return Builder<CustodyImportDispute>
     */
    public function scope(Builder $query, User $user): Builder
    {
        if ($user->can(Permission::CustodyImportDisputesDecide->value)) {
            return $query;
        }

        $fallback = [];

        if ($this->isExecutive($user)) {
            // The CEO / Deputy see a pending dispute only while they are its fallback deciders (few rows: in PHP).
            $fallback = CustodyImportDispute::query()->where('status', ImportDisputeStatus::Pending)->get()
                ->filter(fn (CustodyImportDispute $d): bool => $this->mayDecide($user, $d))->modelKeys();
        }

        return $query->where(function (Builder $q) use ($user, $fallback): void {
            $q->where('submitted_by_user_id', $user->id)->orWhere('decided_by_user_id', $user->id);

            if ($user->employee_id !== null) {
                $q->orWhere('employee_id', $user->employee_id);
            }

            if ($fallback !== []) {
                $q->orWhereIn('id', $fallback);
            }
        });
    }

    /** The user who uploaded the import the disputed rows came from. */
    public function importerId(CustodyImportDispute $dispute): ?string
    {
        return $dispute->storeImport?->uploaded_by_user_id;
    }

    private function isParty(User $user, CustodyImportDispute $dispute): bool
    {
        return OwnRecordGuard::same($dispute->submitted_by_user_id, $user->id) || OwnRecordGuard::isOwn($user, $dispute->employee_id);
    }

    /** Never the importer of those rows, never the submitter or the holder (H-04). */
    private function isExcluded(User $user, CustodyImportDispute $dispute): bool
    {
        return $this->isParty($user, $dispute) || OwnRecordGuard::same($this->importerId($dispute), $user->id);
    }

    private function isExecutive(User $user): bool
    {
        return $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }
}
