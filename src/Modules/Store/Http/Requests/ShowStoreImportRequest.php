<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Modules\Identity\Models\User;

/** GET store/imports/{id}: any account; StoreImportAccess answers 404 to everyone but the uploader. */
final class ShowStoreImportRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
