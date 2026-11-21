<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;

final class MonitorPerformanceRequest extends FormRequest
{
    /** performance.monitor: HR and the Deputy CEO (Phase 9). */
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::PerformanceMonitor->value) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            /** Optional: one month; the whole year otherwise. */
            'month' => ['sometimes', 'integer', 'between:1,12'],
        ];
    }
}
