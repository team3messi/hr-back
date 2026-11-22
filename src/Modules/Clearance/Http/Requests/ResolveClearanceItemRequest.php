<?php

declare(strict_types=1);

namespace Modules\Clearance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Clearance\Enums\ClearanceItemStatus;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Identity\Models\User;
use RuntimeException;

/** POST clearances/{clearance}/items/{item}/resolve: done | not_applicable (authorized before validation: 403 / 404). */
final class ResolveClearanceItemRequest extends FormRequest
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
            /** done | not_applicable (custody items close through the custody return / write-off flows). */
            'status' => ['required', Rule::in([ClearanceItemStatus::Done->value, ClearanceItemStatus::NotApplicable->value])],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function status(): ClearanceItemStatus
    {
        return ClearanceItemStatus::from($this->string('status')->toString());
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }
}
