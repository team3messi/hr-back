<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\ResolvesComplaint;

final class DiscloseComplaintRequest extends FormRequest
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
            /** Employees (accused, or the accused's manager) who may read the outcome (status + closing note only). */
            'disclose_to' => ['required', 'array', 'min:1', 'max:20'],
            'disclose_to.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /** @return list<string> */
    public function discloseTo(): array
    {
        return array_values(array_filter($this->array('disclose_to'), is_string(...)));
    }
}
