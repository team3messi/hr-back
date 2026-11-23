<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** R5: a record the caller may not see → 404; seen but neither HR (`inventory.manage`) nor the storekeeper (`custody.manage`) → 403. */
final class SplitCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $record = $this->route('custody');

        if (! $user instanceof User || ! $record instanceof CustodyRecord) {
            return false;
        }

        if (Gate::forUser($user)->denies(CustodyPolicy::VIEW_RECORD, [$record])) {
            throw new NotFoundHttpException;
        }

        return $user->can(Permission::InventoryManage->value) || $user->can(Permission::CustodyManage->value);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The condition of the part split off: new | used | damaged (not the record's own). */
            'condition' => ['required', Rule::enum(CustodyCondition::class)],
            /** Decimal (max 3 places), more than 0 and less than the record's quantity. */
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ];
    }

    public function condition(): CustodyCondition
    {
        return CustodyCondition::from($this->string('condition')->toString());
    }

    public function quantity(): string
    {
        return $this->string('quantity')->toString();
    }
}
