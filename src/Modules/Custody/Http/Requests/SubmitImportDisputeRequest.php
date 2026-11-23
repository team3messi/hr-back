<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** D3: a recipient disputes chosen lines of their import summary (any signed-in account; the action checks ownership). */
final class SubmitImportDisputeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The import of the summary. */
            'import_id' => ['required', 'uuid'],
            /** The disputed custody records: open custody that import opened in YOUR name (or your department's). */
            'custody_record_ids' => ['required', 'array', 'min:1', 'max:500'],
            'custody_record_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    public function importId(): string
    {
        return OwnRecordGuard::canonical($this->string('import_id')->toString());
    }

    /** @return list<string> */
    public function recordIds(): array
    {
        return array_values(array_unique(array_map(
            fn (mixed $id): string => OwnRecordGuard::canonical(is_string($id) ? $id : ''),
            (array) $this->input('custody_record_ids', []),
        )));
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
