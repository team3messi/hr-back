<?php

declare(strict_types=1);

namespace Modules\Clearance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Identity\Models\User;
use RuntimeException;

/** POST clearances/{clearance}/items: a manual item (authorized before validation: 403 / 404). */
final class AddClearanceItemRequest extends FormRequest
{
    public function authorize(ClearanceAccess $access): bool
    {
        $clearance = $this->route('clearance');

        if ($clearance instanceof Clearance) {
            $access->authorizeAct($this->viewer(), $clearance);
        }

        return $clearance instanceof Clearance;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }
}
