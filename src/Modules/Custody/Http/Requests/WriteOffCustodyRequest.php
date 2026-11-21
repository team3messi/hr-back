<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Custody\Models\CustodyRecord;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** Administration writes off custody (custody.write_off), reason required. */
final class WriteOffCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $record = $this->route('custody');

        if (! $user instanceof User) {
            return false;
        }

        // H-04: never a write-off of custody one holds personally (another HR member, or the CEO / Deputy when none exists).
        if ($record instanceof CustodyRecord && $record->holder_employee_id !== null) {
            return OwnRecordGuard::mayActOn($user, $record->holder_employee_id, Permission::CustodyWriteOff);
        }

        return $user->can(Permission::CustodyWriteOff->value);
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
