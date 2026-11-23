<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** V25: the storekeeper's recipient picker: `store.handover` or `custody.manage` holders only (authorized before validation). */
final class StoreRecipientsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && ($user->can(Permission::StoreHandover->value) || $user->can(Permission::CustodyManage->value));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Name (Arabic / English) or employee number. */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    public function search(): ?string
    {
        return $this->filled('search') ? $this->string('search')->trim()->toString() : null;
    }
}
