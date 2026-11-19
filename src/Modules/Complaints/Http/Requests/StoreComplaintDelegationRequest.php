<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Identity\Enums\Role;

final class StoreComplaintDelegationRequest extends FormRequest
{
    /** Only a CEO (CEO channel) or an owner (owner channel) records a delegation, personally. */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->hasRole(Role::Ceo->value) || $user->hasRole(Role::Owner->value));
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** ceo (a CEO's delegate for very confidential complaints) | owner (the owner's delegate / board). */
            'channel' => ['required', Rule::in([ComplaintChannel::Ceo->value, ComplaintChannel::Owner->value])],
            'delegate_user_id' => ['required', 'uuid', 'exists:users,id'],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function channel(): ComplaintChannel
    {
        return $this->enum('channel', ComplaintChannel::class) ?? throw new LogicException('channel is validated as required.');
    }

    public function startsOn(): CarbonInterface
    {
        return $this->date('starts_on', 'Y-m-d') ?? throw new LogicException('starts_on is validated as required.');
    }

    public function endsOn(): CarbonInterface
    {
        return $this->date('ends_on', 'Y-m-d') ?? throw new LogicException('ends_on is validated as required.');
    }
}
