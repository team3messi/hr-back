<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Http\Requests\Concerns\AccusedRules;

final class PreviewComplaintLevelRequest extends FormRequest
{
    use AccusedRules;

    /** Filing (and previewing) needs an employee record. */
    public function authorize(): bool
    {
        return $this->hasEmployeeRecord();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->accusedRules();
    }
}
