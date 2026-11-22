<?php

declare(strict_types=1);

namespace Modules\Exports\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;

/**
 * POST exports {list, format, filters}. Unknown list → 422 (`list`); the filters' meaning is checked by the list's own
 * request rules when the export is requested (RequestExport). Here only their shape: an object of plain values.
 */
final class StoreExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'list' => ['required', 'string', Rule::enum(ExportList::class)],
            'format' => ['required', 'string', Rule::enum(ExportFormat::class)],
            'filters' => ['sometimes', 'nullable', 'array', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                foreach (is_array($value) ? array_keys($value) : [] as $key) {
                    if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1) {
                        $fail(__('exports.invalid_filters'));

                        return;
                    }
                }
            }],
            'filters.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                $values = is_array($value) ? $value : [$value];

                if (is_array($value) && (! array_is_list($value) || count($value) > 100)) {
                    $fail(__('exports.invalid_filters'));

                    return;
                }

                foreach ($values as $item) {
                    if (! (is_string($item) || is_int($item) || is_float($item) || is_bool($item)) || (is_string($item) && mb_strlen($item) > 255)) {
                        $fail(__('exports.invalid_filters'));

                        return;
                    }
                }
            }],
        ];
    }

    public function exportList(): ExportList
    {
        return ExportList::from($this->string('list')->toString());
    }

    public function exportFormat(): ExportFormat
    {
        return ExportFormat::from($this->string('format')->toString());
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $filters = $this->validated('filters');

        if (! is_array($filters)) {
            return [];
        }

        $out = [];

        foreach ($filters as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
