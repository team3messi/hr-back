<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** GET (any logged-in user; scoped by ListThankYouLetters) or POST (thank_you.draft, never for oneself) thank-you letters. */
final class ThankYouLetterIndexRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        if (! $this->isMethod('POST')) {
            return true;
        }

        // Owner decision: nobody drafts a thank-you letter for themselves (403, before validation).
        $employeeId = $this->input('employee_id');

        return $user->can(Permission::ThankYouDraft->value) && $employeeId !== $user->employee_id;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')->withoutTrashed()],
                'subject' => ['required', 'string', 'max:255'],
                /** Fills {{reason}} in the active thank-you template. */
                'reason' => ['required', 'string', 'max:5000'],
            ];
        }

        return [
            ...$this->paginationRules(),
            'employee_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::enum(ThankYouStatus::class)],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new \RuntimeException('Authorized without a user.');
    }

    public function filter(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
