<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Attendance\Http\Requests\Concerns\AuthorizesQuarantineReview;

/** B4-1: the body of POST attendance/quarantined-punches/{punch}/void (same rights as the review: G-46, H-16). */
final class VoidQuarantinedPunchRequest extends FormRequest
{
    use AuthorizesQuarantineReview;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** Why it is voided (audited, required). */
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
