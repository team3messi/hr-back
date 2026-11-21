<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Leave\Models\LeaveRequest;

final class ShortenLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('leaveRequest');

        return $request instanceof LeaveRequest && Gate::allows('shorten', $request);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Y-m-d new last day: on or after the start, before the current end, and not before yesterday (H-21). */
            'ends_on' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function newEnd(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('ends_on')->toString());
    }
}
