<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** CO1: HR registers a letter (`correspondence.manage`, authorized before validation). */
final class StoreCorrespondenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::CorrespondenceManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** incoming | outgoing (fixed once registered: the number depends on it) */
            'direction' => ['required', Rule::enum(CorrespondenceDirection::class)],
            'letter_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            /** The sender (incoming) or the recipient (outgoing). */
            'counterparty' => ['required', 'string', 'max:255'],
            'subject' => ['required', 'string', 'max:500'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_confidential' => ['required', 'boolean'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            /** The sender's own number. */
            'external_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** CO5: an outgoing letter answering an incoming one you see. */
            'in_reply_to_id' => ['sometimes', 'nullable', 'uuid'],
            /** C4: the employees the letter concerns (a confidential letter is never shown to them). */
            'concerns' => ['sometimes', 'array', 'max:50'],
            'concerns.*' => ['uuid', 'distinct:ignore_case', 'exists:employees,id'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
