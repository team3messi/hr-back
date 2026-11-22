<?php

declare(strict_types=1);

namespace Modules\Clearance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use RuntimeException;

/** GET clearances: HR (clearance.manage); the CEO / the Deputy only when no active clearance.manage holder exists (C1). */
final class ClearanceIndexRequest extends FormRequest
{
    use HasPagination;

    public function authorize(ClearanceAccess $access): bool
    {
        $user = $this->user();

        return $user instanceof User && $access->mayList($user);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            'status' => ['sometimes', Rule::enum(ClearanceStatus::class)],
        ];
    }

    public function status(): ?ClearanceStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? ClearanceStatus::from($status) : null;
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }
}
