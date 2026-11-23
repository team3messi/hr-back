<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StoreImportTemplate;
use Modules\Store\Models\StoreImport;

/** The same rights as the upload: store.import; template=rooms also inventory.manage (403 before validation). */
final class StoreImportTemplateRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        return $this->query('template') === StoreImportTemplate::Rooms->value
            ? $user->can('createRooms', StoreImport::class)
            : $user->can('create', StoreImport::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** store (default): the store workbook's two sheets; rooms: one room inventory form. */
            'template' => ['sometimes', Rule::enum(StoreImportTemplate::class)],
        ];
    }

    public function template(): StoreImportTemplate
    {
        return $this->enum('template', StoreImportTemplate::class) ?? StoreImportTemplate::Store;
    }
}
