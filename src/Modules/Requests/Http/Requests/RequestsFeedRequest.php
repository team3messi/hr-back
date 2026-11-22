<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Requests\Enums\FeedScope;
use Modules\Requests\Enums\FeedType;
use Modules\Requests\Rules\KeysetCursor;

/** F2: the unified requests feed. Any signed-in user; the scope decides the rows (filters only narrow them). */
final class RequestsFeedRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** mine | team | awaiting_me */
            'scope' => ['required', Rule::enum(FeedScope::class)],
            /** leave_request | administrative_need | fingerprint_correction | item_request | memo | fault_report */
            'type' => ['sometimes', Rule::enum(FeedType::class)],
            /** The request's own status (e.g. pending, approved, rejected, cancelled, completed, resolved). */
            'status' => ['sometimes', 'string', 'max:32'],
            /** Submitted on or after (Y-m-d). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Submitted on or before (Y-m-d). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            /** Only this employee's requests, within the scope (never widens it). */
            'employee_id' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            /** The opaque meta.next_cursor of the previous page. */
            'cursor' => ['sometimes', 'string', 'max:1024', new KeysetCursor],
        ];
    }

    public function scope(): FeedScope
    {
        return FeedScope::from($this->string('scope')->toString());
    }

    /** @return array{type: ?FeedType, status: ?string, from: ?CarbonImmutable, to: ?CarbonImmutable, employee_id: ?string} */
    public function filters(): array
    {
        return [
            'type' => $this->enum('type', FeedType::class),
            'status' => $this->filled('status') ? $this->string('status')->toString() : null,
            'from' => $this->filled('from') ? CarbonImmutable::parse($this->string('from')->toString()) : null,
            'to' => $this->filled('to') ? CarbonImmutable::parse($this->string('to')->toString()) : null,
            'employee_id' => $this->filled('employee_id') ? $this->string('employee_id')->toString() : null,
        ];
    }
}
