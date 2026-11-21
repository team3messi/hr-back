<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Policies\TerminationRequestAccess;
use Modules\Identity\Models\User;

final class ListTerminationRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && TerminationRequestAccess::mayList($user);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(TerminationRequestStatus::class)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function status(): ?TerminationRequestStatus
    {
        return $this->enum('status', TerminationRequestStatus::class);
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
