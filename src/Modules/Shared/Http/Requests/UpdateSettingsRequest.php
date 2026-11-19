<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;

final class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::SettingsManage->value) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /**
             * Weekend days as day numbers (0 = Sunday … 5 = Friday, 6 = Saturday). Unique;
             * at least one working day must remain (max 6 entries).
             */
            'weekend_days' => ['sometimes', 'array', 'min:1', 'max:6'],
            'weekend_days.*' => ['required', 'integer', 'distinct', 'between:0,6'],
        ];
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('weekend_days')) {
            /** @var list<int|string> $days */
            $days = $this->validated('weekend_days');
            $days = array_map(intval(...), $days);
            sort($days);
            $changes['weekend_days'] = $days;
        }

        return $changes;
    }
}
