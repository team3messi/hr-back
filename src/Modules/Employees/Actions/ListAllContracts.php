<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;

/** F5: every (not deleted) contract, for HR. The caller is authorized by the request (`contracts.view_all`). */
final class ListAllContracts
{
    /**
     * @param  array{status: ?string, ends_before: ?CarbonImmutable, employment_type: ?EmploymentType, sort: ?string, salary_min: ?string, salary_max: ?string}  $filters
     * @return LengthAwarePaginator<int, Contract>
     */
    public function handle(array $filters, int $perPage): LengthAwarePaginator
    {
        $today = CarbonImmutable::today()->toDateString();

        return Contract::query()->with(Contract::SUMMARY)
            ->when($filters['status'] === 'active', fn (Builder $q) => $q->where('starts_on', '<=', $today)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhere('ends_on', '>=', $today)))
            ->when($filters['status'] === 'upcoming', fn (Builder $q) => $q->where('starts_on', '>', $today))
            ->when($filters['status'] === 'ended', fn (Builder $q) => $q->where('ends_on', '<', $today))
            ->when($filters['ends_before'], fn (Builder $q, CarbonImmutable $before) => $q->where('ends_on', '<', $before->toDateString()))
            ->when($filters['employment_type'], fn (Builder $q, EmploymentType $type) => $q->where('type', $type->value))
            ->when($filters['salary_min'] !== null, fn (Builder $q) => $q->where('salary', '>=', $filters['salary_min']))
            ->when($filters['salary_max'] !== null, fn (Builder $q) => $q->where('salary', '<=', $filters['salary_max']))
            ->when(
                $filters['sort'] !== null,
                // Contracts without a salary come last in both directions.
                fn (Builder $q) => $q->orderByRaw($filters['sort'] === '-salary' ? 'salary DESC NULLS LAST' : 'salary ASC NULLS LAST'),
                fn (Builder $q) => $q->orderByRaw('ends_on ASC NULLS LAST')->orderByDesc('starts_on'),
            )
            ->orderBy('id')
            ->paginate($perPage);
    }
}
