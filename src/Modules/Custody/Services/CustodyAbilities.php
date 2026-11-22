<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Services\Decimal;

/**
 * F3 (Phase 10): what the viewer may do on a custody record NOW, from the endpoints' own rules (Return / Transfer /
 * WriteOffCustodyRequest authorize + the actions' state checks). Never depends on a body (M-3).
 */
final readonly class CustodyAbilities
{
    public function __construct(private CustodyRecords $records) {}

    /** @return array{return: bool, transfer: bool, write_off: bool} */
    public function for(?User $viewer, CustodyRecord $record, ?string $openQuantity = null): array
    {
        if (! $viewer instanceof User || ! $viewer->is_active || $record->status !== CustodyStatus::Open) {
            return ['return' => false, 'transfer' => false, 'write_off' => false];
        }

        $open = $openQuantity ?? $this->records->openQuantity($record); // lists pass the pre-loaded sums (no N+1)
        $hasOpen = Decimal::cmp($open, '0') > 0;
        $manage = $viewer->can(Permission::CustodyManage->value);

        return [
            'return' => $manage && $hasOpen,
            // TransferCustody: the whole quantity must still be held (no partial transfer).
            'transfer' => $manage && Decimal::cmp($open, CustodyRecords::decimal($record->quantity)) === 0,
            // WriteOffCustodyRequest: never custody one holds personally (H-04; another HR member / the CEO or Deputy).
            'write_off' => $hasOpen && ($record->holder_employee_id !== null
                ? OwnRecordGuard::mayActOn($viewer, $record->holder_employee_id, Permission::CustodyWriteOff)
                : $viewer->can(Permission::CustodyWriteOff->value)),
        ];
    }
}
