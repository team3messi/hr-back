<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Carbon\CarbonImmutable;
use Modules\Store\Enums\RecipientType;

/**
 * A handover-sheet row to apply. Exactly one of itemId (an existing item) / itemRow (a NEW item: that items-sheet
 * row) is set. recipientId is the employee or department after the uploader's choices; receivedByEmployeeId the
 * employee themselves, or the department's follow-up person / manager.
 */
final readonly class PlannedHandover
{
    public function __construct(
        public int $row,
        public ?string $itemId,
        public ?int $itemRow,
        public string $quantity,
        public CarbonImmutable $date,
        public RecipientType $recipientType,
        public string $recipientId,
        public string $receivedByEmployeeId,
        public ?string $notes,
    ) {}
}
