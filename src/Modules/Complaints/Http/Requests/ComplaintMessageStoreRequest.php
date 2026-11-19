<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\InteractsWithVisibleComplaint;

/** Post a message: the complainant (shared only) or a current handler (shared or internal), while open. */
final class ComplaintMessageStoreRequest extends FormRequest
{
    use InteractsWithVisibleComplaint;

    public const int MAX_LENGTH = 5_000;

    public function authorize(): bool
    {
        return $this->authorizeComplaintRoles([ViewerRole::Complainant, ViewerRole::Handler]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $audiences = $this->viewerRole() === ViewerRole::Handler ? MessageAudience::cases() : [MessageAudience::Shared];

        return [
            'body' => ['required', 'string', 'max:'.self::MAX_LENGTH],
            /** `shared` (complainant + handlers, the default) or `internal` (handlers only; not for the complainant). */
            'audience' => ['sometimes', Rule::in(array_map(fn (MessageAudience $a): string => $a->value, $audiences))],
        ];
    }

    public function audience(): MessageAudience
    {
        return $this->filled('audience') ? $this->enum('audience', MessageAudience::class) ?? MessageAudience::Shared : MessageAudience::Shared;
    }
}
