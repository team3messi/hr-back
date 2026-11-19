<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Actions\DecideDamagedReturn;
use Modules\Identity\Enums\Permission;

/** Administration decides a damaged return (custody.write_off). */
final class DecideReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::CustodyWriteOff->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** repaired (back to stock) | written_off */
            'decision' => ['required', Rule::in([DecideDamagedReturn::REPAIRED, DecideDamagedReturn::WRITTEN_OFF])],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    public function decision(): string
    {
        return $this->string('decision')->toString();
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
