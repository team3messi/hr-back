<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Services\LevelResolver;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * The minimum level forced by a list of accused (1–5, distinct), so the form can show it before filing.
 * Also used by FileComplaint and the live re-check on a raise.
 */
final readonly class PreviewComplaintLevel
{
    public const int MAX_ACCUSED = 5;

    public function __construct(private LevelResolver $resolver) {}

    /**
     * @param  list<array{type: ComplaintPartyType, id: string}>  $accused
     * @return array{minimum_level: ComplaintLevel}
     */
    public function handle(Employee $complainant, array $accused): array
    {
        return ['minimum_level' => $this->resolve($complainant, $accused)['minimum_level']];
    }

    /**
     * @param  list<array{type: ComplaintPartyType, id: string}>  $accused
     * @return array{minimum_level: ComplaintLevel, parties: list<array{party_type: ComplaintPartyType, employee_id: string|null, department_id: string|null, forced_level: ComplaintLevel, forced_reason: ForcedLevelReason}>}
     */
    public function resolve(Employee $complainant, array $accused): array
    {
        if ($accused === [] || count($accused) > self::MAX_ACCUSED) {
            throw ValidationException::withMessages(['accused' => __('complaints.accused_count', ['max' => self::MAX_ACCUSED])]);
        }

        $parties = [];
        $seen = [];

        foreach ($accused as $index => $entry) {
            $key = $entry['type']->value.':'.$entry['id'];

            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["accused.{$index}.id" => __('complaints.accused_duplicate')]);
            }

            $seen[$key] = true;
            $target = $entry['type'] === ComplaintPartyType::Employee
                ? Employee::query()->whereKey($entry['id'])->where('status', 'active')->first()
                : Department::query()->whereKey($entry['id'])->first();

            if ($target === null) {
                throw ValidationException::withMessages(["accused.{$index}.id" => __('complaints.accused_unknown')]);
            }

            $forced = $this->resolver->forParty($complainant, $entry['type'], $target);

            $parties[] = [
                'party_type' => $entry['type'],
                'employee_id' => $target instanceof Employee ? $target->id : null,
                'department_id' => $target instanceof Department ? $target->id : null,
                'forced_level' => $forced['level'],
                'forced_reason' => $forced['reason'],
            ];
        }

        return [
            'minimum_level' => ComplaintLevel::strictest(...array_map(fn (array $party): ComplaintLevel => $party['forced_level'], $parties)),
            'parties' => $parties,
        ];
    }
}
