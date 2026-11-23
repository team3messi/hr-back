<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Identity\Models\User;

/**
 * PATCH store/imports/{id}/choices: one entry per flagged row with exactly one of employee_id | department_id |
 * accept_suggestion | skip. Authorization (uploader only, else 404) is StoreImportAccess's.
 */
final class StoreImportChoicesRequest extends StoreFormRequest
{
    private const array KINDS = ['employee_id', 'department_id', 'room_id', 'accept_suggestion', 'skip'];

    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'choices' => ['required', 'array', 'min:1', 'max:1000'],
            'choices.*' => ['required', 'array:sheet,row,employee_id,department_id,room_id,accept_suggestion,skip'],
            /** Store workbook: items | handovers; room forms: the 1-based sheet index ("1", "2", …). */
            'choices.*.sheet' => ['required', 'string', 'regex:/^(items|handovers|[1-9][0-9]{0,3})$/'],
            /** The Excel row; omitted for a room choice (it applies to the whole sheet). */
            'choices.*.row' => ['required_without:choices.*.room_id', 'integer', 'min:1', 'max:1000000'],
            /** Room forms: the active room this sheet is about (a department-only or unknown room text). */
            'choices.*.room_id' => ['sometimes', 'uuid', Rule::exists('rooms', 'id')->where('is_active', true)],
            /** The employee who received the item (D7 manual choice). */
            'choices.*.employee_id' => ['sometimes', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            /** Department custody instead (D7). */
            'choices.*.department_id' => ['sometimes', 'uuid', Rule::exists('departments', 'id')->where('is_active', true)],
            /** Accept the letter-folded suggestion (D7); false clears it. */
            'choices.*.accept_suggestion' => ['sometimes', 'boolean'],
            /** Leave the row out of the import; false clears it. */
            'choices.*.skip' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ($this->array('choices') as $index => $choice) {
                if (is_array($choice) && count(array_intersect(array_keys($choice), self::KINDS)) !== 1) {
                    $validator->errors()->add("choices.{$index}", __('store_import.choices.exactly_one'));
                }
            }
        }];
    }

    /** @return list<array{sheet: string, row: int|null, employee_id?: string, department_id?: string, room_id?: string, accept_suggestion?: bool, skip?: bool}> */
    public function choices(): array
    {
        $choices = [];

        foreach ($this->array('choices') as $choice) {
            if (! is_array($choice)) {
                continue;
            }

            $entry = ['sheet' => (string) $choice['sheet'], 'row' => isset($choice['row']) ? (int) $choice['row'] : null];

            foreach (['employee_id', 'department_id', 'room_id'] as $key) {
                if (is_string($choice[$key] ?? null)) {
                    $entry[$key] = strtolower($choice[$key]);
                }
            }

            foreach (['accept_suggestion', 'skip'] as $key) {
                if (array_key_exists($key, $choice)) {
                    $entry[$key] = filter_var($choice[$key], FILTER_VALIDATE_BOOLEAN);
                }
            }

            $choices[] = $entry;
        }

        return $choices;
    }
}
