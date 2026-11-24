<?php

declare(strict_types=1);

namespace Modules\HrImports\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\HrImports\Enums\HrImportChoice;

/** PATCH hr-imports/{id}/choices (access: the uploader only, checked by HrImportAccess before validation). */
final class HrImportChoicesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'choices' => ['required', 'array', 'min:1', 'max:10000'],
            /** The Excel row number (header = 1). */
            'choices.*.row' => ['required', 'integer', 'min:2'],
            /** skip (any row) | update (an existing employee number, employees only). */
            'choices.*.action' => ['required', Rule::enum(HrImportChoice::class)],
        ];
    }

    /** @return list<array{row: int, action: HrImportChoice}> */
    public function choices(): array
    {
        $out = [];

        foreach (array_keys($this->array('choices')) as $i) {
            $out[] = [
                'row' => $this->integer("choices.{$i}.row"),
                'action' => HrImportChoice::from($this->string("choices.{$i}.action")->toString()),
            ];
        }

        return $out;
    }
}
