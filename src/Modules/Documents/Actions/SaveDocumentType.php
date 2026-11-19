<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Modules\Documents\Models\DocumentType;

final class SaveDocumentType
{
    /** @param  array<string, mixed>  $attributes */
    public function handle(?DocumentType $type, array $attributes): DocumentType
    {
        $type ??= new DocumentType([
            'visible_to_manager' => false,
            'is_financial' => false,
            'has_expiry' => false,
            'is_active' => true,
        ]);

        $type->fill($attributes)->save();

        return $type;
    }
}
