<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\ResolvesComplaint;

final class CloseComplaintRequest extends FormRequest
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
            /** Shown to the complainant (and to anyone the outcome is disclosed to). */
            'closing_note' => ['required', 'string', 'max:10000'],
            /** Optional: employees (accused, or the accused's manager) who may read the outcome. Default: nobody. */
            'disclose_to' => ['sometimes', 'array', 'max:20'],
            'disclose_to.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /** @return list<string> */
    public function discloseTo(): array
    {
        return array_values(array_filter($this->array('disclose_to'), is_string(...)));
    }
}
