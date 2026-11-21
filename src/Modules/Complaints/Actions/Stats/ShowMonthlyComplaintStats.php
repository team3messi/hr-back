<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\Stats;

use Carbon\CarbonImmutable;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;

/**
 * §13.2-5 + plan §2: the monthly report (the Deputy CEO since Phase 9, V4), COUNTS ONLY (no names, no details, no per-department breakdown).
 *
 * - confidential: complaints filed in the month whose level is confidential or very confidential (combined, so the
 *   CEO channel's activity isn't revealed on its own);
 * - overdue: complaints of every level except those against the CEO whose deadline fell in the month and that were not
 *   closed by then;
 * - complaints the reader is a party to (complainant or accused) are left out;
 * - 1 and 2 are shown as "<3" (count null), so a small number can't point at a person.
 */
final readonly class ShowMonthlyComplaintStats
{
    public const int SUPPRESS_BELOW = 3;

    public function __construct(private ComplaintVisibility $visibility) {}

    /** @return array{year: int, month: int, confidential: array{count: int|null, display: string}, overdue: array{count: int|null, display: string}} */
    public function handle(User $reader, int $year, int $month): array
    {
        $from = CarbonImmutable::create($year, $month, 1)?->startOfMonth() ?? CarbonImmutable::now()->startOfMonth();
        $to = $from->addMonth();
        $deadline = CarbonImmutable::now()->min($to);

        $confidential = Complaint::query()
            ->with('parties.department')
            ->whereIn('level', [ComplaintLevel::Confidential, ComplaintLevel::VeryConfidential])
            ->where('submitted_at', '>=', $from)
            ->where('submitted_at', '<', $to)
            ->get();

        $overdue = Complaint::query()
            ->with('parties.department')
            ->where('level', '!=', ComplaintLevel::CeoAccused)
            ->where('due_at', '>=', $from)
            ->where('due_at', '<', $deadline)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhereColumn('closed_at', '>', 'due_at'))
            ->get();

        return [
            'year' => $year,
            'month' => $month,
            'confidential' => $this->display($this->countWithoutParty($confidential, $reader)),
            'overdue' => $this->display($this->countWithoutParty($overdue, $reader)),
        ];
    }

    /** @param  iterable<Complaint>  $complaints */
    private function countWithoutParty(iterable $complaints, User $reader): int
    {
        $count = 0;

        foreach ($complaints as $complaint) {
            $isComplainant = $reader->employee_id !== null && $complaint->complainant_employee_id === $reader->employee_id;

            if (! $isComplainant && ! $this->visibility->isParty($reader, $complaint)) {
                $count++;
            }
        }

        return $count;
    }

    /** @return array{count: int|null, display: string} */
    private function display(int $count): array
    {
        if ($count > 0 && $count < self::SUPPRESS_BELOW) {
            return ['count' => null, 'display' => '<'.self::SUPPRESS_BELOW];
        }

        return ['count' => $count, 'display' => (string) $count];
    }
}
