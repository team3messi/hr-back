<?php

declare(strict_types=1);

namespace Modules\Requests\Data;

use Modules\Requests\Enums\RequestHistoryType;

/** One raw row of the request-history UNION (see ListEmployeeRequestHistory). */
final readonly class RequestHistoryRow
{
    public function __construct(
        public RequestHistoryType $type,
        public string $id,
        public ?string $number,
        public ?string $title,
        public string $status,
        public string $submittedAt,
        public ?string $submittedByUserId,
        public ?string $refId,
        public ?string $startsOn,
        public ?string $endsOn,
        public ?string $startsAt,
        public ?string $endsAt,
        public ?string $outcomeNote,
        public ?string $outcomeAt,
        public ?string $outcomeByUserId,
        public bool $recorded,
    ) {}

    public static function fromDatabase(object $row): self
    {
        $values = get_object_vars($row);
        $string = fn (string $key): ?string => isset($values[$key]) && is_scalar($values[$key]) ? (string) $values[$key] : null;

        return new self(
            type: RequestHistoryType::from($string('type') ?? ''),
            id: $string('id') ?? '',
            number: $string('number'),
            title: $string('title'),
            status: $string('status') ?? '',
            submittedAt: $string('submitted_at') ?? '',
            submittedByUserId: $string('submitted_by_user_id'),
            refId: $string('ref_id'),
            startsOn: $string('starts_on'),
            endsOn: $string('ends_on'),
            startsAt: $string('starts_at'),
            endsAt: $string('ends_at'),
            outcomeNote: $string('outcome_note'),
            outcomeAt: $string('outcome_at'),
            outcomeByUserId: $string('outcome_by_user_id'),
            recorded: (bool) ($values['recorded'] ?? false),
        );
    }
}
