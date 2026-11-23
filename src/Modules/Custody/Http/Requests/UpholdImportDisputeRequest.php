<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Enums\ImportDisputeAction;
use Modules\Shared\Services\OwnRecordGuard;

/** Uphold an imported-custody dispute (D4): close ("imported in error", stock back) or transfer to the right holder. */
final class UpholdImportDisputeRequest extends DecideImportDisputeRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:2000'],
            /** close | transfer */
            'action' => ['required', Rule::enum(ImportDisputeAction::class)],
            /** Transfer only: employee | department. */
            'holder_type' => ['exclude_unless:action,transfer', 'required', Rule::enum(HolderType::class)],
            /** Transfer only: the new holder (an active employee, or a department with a follow-up person / manager). */
            'holder_id' => ['exclude_unless:action,transfer', 'required', 'uuid'],
        ];
    }

    public function action(): ImportDisputeAction
    {
        return ImportDisputeAction::from($this->string('action')->toString());
    }

    /** @return array{type: HolderType, id: string}|null */
    public function newHolder(): ?array
    {
        if ($this->action() !== ImportDisputeAction::Transfer) {
            return null;
        }

        return ['type' => HolderType::from($this->string('holder_type')->toString()), 'id' => OwnRecordGuard::canonical($this->string('holder_id')->toString())];
    }
}
