<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Workflow\Models\ApprovalChain;

final class UpdateApprovalChainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', ApprovalChain::class);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name_ar' => ['sometimes', 'required', 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Without an active chain, requests of this type cannot be submitted (422). */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array{name_ar?: string, name_en?: string|null, is_active?: bool} */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('name_ar')) {
            $changes['name_ar'] = $this->string('name_ar')->toString();
        }

        if ($this->has('name_en')) {
            $changes['name_en'] = $this->filled('name_en') ? $this->string('name_en')->toString() : null;
        }

        if ($this->has('is_active')) {
            $changes['is_active'] = $this->boolean('is_active');
        }

        return $changes;
    }
}
