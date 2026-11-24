<?php

declare(strict_types=1);

namespace Modules\HrImports\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\HrImports\Enums\HrImportKind;
use Modules\Identity\Enums\Permission;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** GET hr-imports/{kind}/template: hr_imports.manage only. */
final class HrImportTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! ($this->user()?->can(Permission::HrImportsManage->value) ?? false)) {
            return false;
        }

        if (HrImportKind::tryFrom((string) $this->route('kind')) === null) {
            throw new NotFoundHttpException; // an unknown kind, after the permission check
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    public function kind(): HrImportKind
    {
        return HrImportKind::from((string) $this->route('kind'));
    }
}
