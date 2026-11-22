<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

use Modules\Documents\Models\DocumentType;
use RuntimeException;

/** The system document types letters are archived as (seeded by HrContentSeeder, looked up by code). */
final class LetterDocuments
{
    public const string THANK_YOU = 'thank_you_letter'; // hidden from managers (they see title + date via the letter)

    public const string WARNING = 'warning';            // hidden from managers

    public function typeId(string $code): string
    {
        $id = DocumentType::query()->where('code', $code)->value('id');

        if (! is_string($id)) {
            throw new RuntimeException("The document type '{$code}' is not seeded (HrContentSeeder).");
        }

        return $id;
    }
}
