<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\ResolvesComplaint;

final class AssignComplaintRequest extends FormRequest
{
    use ResolvesComplaint;

    public function authorize(): bool
    {
        return $this->allowsComplaintRole(ViewerRole::Handler);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** Another current handler of this complaint. */
            'user_id' => ['required', 'uuid', 'exists:users,id'],
        ];
    }
}
