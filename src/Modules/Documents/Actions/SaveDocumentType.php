<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

        // Phase 9: system types (with a code: thank-you letter, warning, contract letter, …) keep their visibility and
        // financial flags; only their names / expiry / activity are editable. V21: so does any type that a RESTRICTED
        // leave type files its attachments under (the medical report: managers must never download it).
        if ($type->exists && ($type->getAttribute('code') !== null || $this->holdsRestrictedLeaveAttachments($type))) {
            foreach (['visible_to_manager', 'is_financial'] as $flag) {
                if (array_key_exists($flag, $attributes) && (bool) $attributes[$flag] !== (bool) $type->getAttribute($flag)) {
                    throw ValidationException::withMessages([$flag => __('documents.system_type_flags_locked')]);
                }
            }
        }

        $type->fill($attributes)->save();

        return $type;
    }

    private function holdsRestrictedLeaveAttachments(DocumentType $type): bool
    {
        return DB::table('leave_types')->where('attachment_document_type_id', $type->getKey())->where('attachment_restricted', true)->exists();
    }
}
