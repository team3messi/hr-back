<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Performance\Models\EvaluationCriterion;

/** Create (POST) or edit (PATCH) a criterion. performance.manage (Administration). Applies to future cycles only. */
final class SaveCriterionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::PerformanceManage->value) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $criterion = $this->route('criterion');
        $creating = $criterion === null;

        return [
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'max:48', 'regex:/^[a-z0-9_]+$/',
                Rule::unique('evaluation_criteria', 'code')->ignore(is_string($criterion) ? $criterion : null)],
            'name_ar' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'position' => ['sometimes', 'integer', 'between:0,1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array{code?: string, name_ar?: string, name_en?: string|null, position?: int, is_active?: bool} */
    public function criterionData(): array
    {
        $data = [];

        foreach (['code', 'name_ar'] as $key) {
            if ($this->has($key)) {
                $data[$key] = $this->string($key)->toString();
            }
        }

        if ($this->has('name_en')) {
            $data['name_en'] = $this->filled('name_en') ? $this->string('name_en')->toString() : null;
        }

        if ($this->has('position')) {
            $data['position'] = $this->integer('position');
        }

        if ($this->has('is_active')) {
            $data['is_active'] = $this->boolean('is_active');
        }

        return $data;
    }

    public function criterion(): ?EvaluationCriterion
    {
        $id = $this->route('criterion');

        return is_string($id) ? EvaluationCriterion::query()->findOrFail($id) : null;
    }
}
