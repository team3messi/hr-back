<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Http\Requests\Concerns\AccusedRules;

final class FileComplaintRequest extends FormRequest
{
    use AccusedRules;

    /** Filing needs an employee record (no anonymous complaints, CP1). */
    public function authorize(): bool
    {
        return $this->hasEmployeeRecord();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** normal | confidential | very_confidential. Raised automatically to what the accused require; ceo_accused (the Deputy CEO alone) is chosen automatically when the CEO is accused. */
            'level' => ['required', Rule::enum(ComplaintLevel::class)->except([ComplaintLevel::CeoAccused])],
            ...$this->accusedRules(),
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            /** An earlier complaint of mine this one refers to (a closed complaint can't be reopened, CP3). */
            'related_complaint_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    public function level(): ComplaintLevel
    {
        return $this->enum('level', ComplaintLevel::class) ?? ComplaintLevel::Normal;
    }
}
