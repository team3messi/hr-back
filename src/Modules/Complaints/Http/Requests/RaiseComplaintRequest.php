<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\ResolvesComplaint;

final class RaiseComplaintRequest extends FormRequest
{
    use ResolvesComplaint;

    public function authorize(): bool
    {
        return $this->allowsComplaintRole(ViewerRole::Complainant, ViewerRole::Handler);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** A higher level: confidential | very_confidential (ceo_accused only when the CEO is accused). Never lower. */
            'level' => ['required', Rule::enum(ComplaintLevel::class)->except([ComplaintLevel::Normal])],
        ];
    }

    public function level(): ComplaintLevel
    {
        return $this->enum('level', ComplaintLevel::class) ?? ComplaintLevel::Confidential;
    }
}
