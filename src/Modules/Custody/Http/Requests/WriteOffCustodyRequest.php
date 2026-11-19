<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;

/** Administration writes off custody (custody.write_off), reason required. */
final class WriteOffCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::CustodyWriteOff->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    public function quantity(): string
    {
        return $this->string('quantity')->toString();
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
