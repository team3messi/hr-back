<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests\Concerns;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Modules\Workflow\Enums\RequestType;

/**
 * The `type` filter of the approval lists (inbox and pending): one or more request types, as `type[]=leave&type[]=memo`
 * or comma-separated `type=leave,memo`. The same rule for every list, so a count always equals its list.
 */
trait FiltersRequestTypes
{
    /** @return array<string, list<mixed>> */
    protected function requestTypeRules(): array
    {
        return [
            /**
             * Only steps of these request types: `type[]=leave&type[]=memo`, or comma-separated `type=leave,memo`.
             *
             * @var list<'leave'|'administrative_need'|'fingerprint_correction'|'store_item'|'memo'>
             */
            'type' => ['sometimes', 'array', 'max:5'],
            'type.*' => ['string', 'distinct', Rule::enum(RequestType::class)],
        ];
    }

    /**
     * The request types asked for (with the older single `request_type`, where a list accepts it); empty = all.
     *
     * @return list<RequestType>
     */
    public function requestTypes(): array
    {
        $values = array_map(strval(...), (array) $this->input('type', []));

        if ($this->filled('request_type')) {
            $values[] = $this->string('request_type')->toString();
        }

        return array_values(array_unique(array_map(fn (string $value): RequestType => RequestType::from($value), $values), SORT_REGULAR));
    }

    /**
     * `request_type` and `type` are aliases: when both are sent they must name the same types (else 422 on `type`).
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->filled('request_type') || ! $this->filled('type') || $validator->errors()->isNotEmpty()) {
                return;
            }

            $types = array_map(strval(...), (array) $this->input('type'));

            if (array_values(array_unique($types)) !== [$this->string('request_type')->toString()]) {
                $validator->errors()->add('type', __('workflow.conflicting_type_filters'));
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('type'))) {
            $this->merge(['type' => array_values(array_filter(explode(',', $this->string('type')->toString())))]);
        }
    }
}
