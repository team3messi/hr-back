<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Complaints\Actions\PreviewComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;

/** @mixin FormRequest */
trait AccusedRules
{
    /** @return array<string, list<mixed>> */
    protected function accusedRules(): array
    {
        return [
            /** The person(s) or department(s) complained against: 1–5, distinct. */
            'accused' => ['required', 'array', 'min:1', 'max:'.PreviewComplaintLevel::MAX_ACCUSED],
            /** employee | department */
            'accused.*.type' => ['required', Rule::enum(ComplaintPartyType::class)],
            'accused.*.id' => ['required', 'uuid'],
        ];
    }

    /** @return list<array{type: ComplaintPartyType, id: string}> */
    public function accused(): array
    {
        $accused = [];

        foreach ($this->array('accused') as $entry) {
            $type = is_array($entry) && is_string($entry['type'] ?? null) ? ComplaintPartyType::tryFrom($entry['type']) : null;
            $id = is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : null;

            if ($type !== null && $id !== null) {
                $accused[] = ['type' => $type, 'id' => $id];
            }
        }

        return $accused;
    }

    protected function hasEmployeeRecord(): bool
    {
        return $this->user()?->employee_id !== null;
    }
}
