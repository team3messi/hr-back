<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Identity\Models\User;

/** Imported-custody disputes: everyone sees what they may (scoped by ImportDisputeAccess). */
final class ListImportDisputesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** pending | rejected | upheld */
            'status' => ['sometimes', Rule::enum(ImportDisputeStatus::class)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    public function statusFilter(): ?ImportDisputeStatus
    {
        return $this->filled('status') ? ImportDisputeStatus::from($this->string('status')->toString()) : null;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
