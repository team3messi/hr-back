<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Store\Models\StoreCategory;

final class SaveCategoryRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return $this->userCan(Permission::StoreManageCatalog);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $category = $this->route('category');
        $required = $category instanceof StoreCategory ? 'sometimes' : 'required';

        return [
            'name_ar' => [$required, 'string', 'max:255', Rule::unique('store_categories', 'name_ar')->ignore($category instanceof StoreCategory ? $category->id : null)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
