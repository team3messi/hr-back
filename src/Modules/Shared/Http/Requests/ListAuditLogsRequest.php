<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListAuditLogsRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AuditView->value) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** Only entries made by this user. */
            'actor_user_id' => ['sometimes', 'uuid'],
            'action' => ['sometimes', Rule::enum(AuditAction::class)],
            /** Subject type as stored, e.g. `Modules\Employees\Models\Employee`. */
            'subject_type' => ['sometimes', 'string', 'max:255'],
            'subject_id' => ['sometimes', 'uuid'],
            /** From this date (inclusive), Y-m-d. */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Until this date (inclusive), Y-m-d. */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...$this->paginationRules(),
        ];
    }

    /** @return array{actor_user_id: string|null, action: string|null, subject_type: string|null, subject_id: string|null, from: Carbon|null, to: Carbon|null} */
    public function filters(): array
    {
        return [
            'actor_user_id' => $this->optionalString('actor_user_id'),
            'action' => $this->optionalString('action'),
            'subject_type' => $this->optionalString('subject_type'),
            'subject_id' => $this->optionalString('subject_id'),
            'from' => $this->filled('from') ? $this->date('from', 'Y-m-d')?->startOfDay() : null,
            'to' => $this->filled('to') ? $this->date('to', 'Y-m-d')?->endOfDay() : null,
        ];
    }

    private function optionalString(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
