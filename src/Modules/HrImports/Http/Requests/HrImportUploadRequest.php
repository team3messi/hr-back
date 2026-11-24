<?php

declare(strict_types=1);

namespace Modules\HrImports\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use LogicException;
use Modules\HrImports\Enums\HrImportKind;
use Modules\Identity\Enums\Permission;
use Modules\Shared\Services\Settings;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST hr-imports/{kind}: one .xlsx (content-checked by the action) within the store import's size setting;
 * hr_imports.manage (403 before validation). Opening balances also need `as_of`.
 */
final class HrImportUploadRequest extends FormRequest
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
        $maxKb = (int) app(Settings::class)->get('store_import_max_mb') * 1024;

        return [
            /** The workbook (.xlsx) with the kind's sheet (see GET hr-imports/{kind}/template). */
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.$maxKb],
            /** Opening balances only (required there): the date the balances are as of (Y-m-d). */
            'as_of' => [$this->kind()->needsAsOf() ? 'required' : 'prohibited', 'date_format:Y-m-d'],
        ];
    }

    public function kind(): HrImportKind
    {
        return HrImportKind::from((string) $this->route('kind'));
    }

    public function asOf(): ?CarbonImmutable
    {
        return $this->filled('as_of') ? CarbonImmutable::createFromFormat('!Y-m-d', $this->string('as_of')->toString()) ?: null : null;
    }

    public function workbook(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw new LogicException('validated');
    }
}
