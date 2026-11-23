<?php

declare(strict_types=1);

namespace Modules\Custody\Contracts;

use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Identity\Models\User;
use Modules\Store\Models\HandoverLine;

/**
 * Opens and closes custody records (ST3/ST4, K2, K8). Called by the Store's handover INSIDE its transaction, and by
 * Custody's own returns / write-offs / transfers. Implemented by Custody (worker 3), bound in its registrar.
 * Never writes stock.
 */
interface CustodyRegistry
{
    /**
     * Opens the custody of one RETURNABLE handover line, inside the caller's (handover) transaction. One record per
     * line: a serial-tracked unit is its own line (unit_id set, quantity 1); otherwise the line's quantity.
     * Holder = the handover's recipient (employee or department); opened_at = the handover's handed_over_at; room =
     * the handover's room (department custody, R4). $details: the room line's condition / serial / notes (R5).
     *
     * @param  array{condition?: CustodyCondition|null, serial?: string|null, notes?: string|null}  $details
     */
    public function open(HandoverLine $line, array $details = []): CustodyRecord;

    /**
     * Closes an OPEN record (status returned | written_off | transferred), locking it FOR UPDATE.
     * 422 (ValidationException on `custody`) when it is not open any more.
     */
    public function close(CustodyRecord $record, CustodyStatus $status, ?User $by, ?string $reason): CustodyRecord;
}
