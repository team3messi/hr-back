<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use LogicException;
use Modules\Identity\Models\User;
use Modules\Shared\Services\Settings;
use Modules\Store\Enums\StoreImportTemplate;
use Modules\Store\Models\StoreImport;

/**
 * POST store/imports: one .xlsx (content-checked by the action) within the size setting; store.import (403 first);
 * template=rooms also needs inventory.manage (HR only).
 */
final class StoreImportUploadRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        return $this->input('template') === StoreImportTemplate::Rooms->value
            ? $user->can('createRooms', StoreImport::class)
            : $user->can('create', StoreImport::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $maxKb = (int) app(Settings::class)->get('store_import_max_mb') * 1024;

        return [
            /** The store workbook (.xlsx), sheets "رصيد المواد" and / or "حركة التسليم". */
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.$maxKb],
            /** D1: update the descriptive fields of existing items (never their stock). */
            'update_details' => ['sometimes', 'boolean'],
            /** store (default): the store workbook; rooms: the room inventory forms, one sheet per room (HR only). */
            'template' => ['sometimes', Rule::enum(StoreImportTemplate::class)],
        ];
    }

    public function template(): StoreImportTemplate
    {
        return $this->enum('template', StoreImportTemplate::class) ?? StoreImportTemplate::Store;
    }

    public function workbook(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw new LogicException('validated');
    }
}
