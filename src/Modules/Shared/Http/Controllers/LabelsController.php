<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Shared\Labels\LabelCatalog;

/**
 * @tags Labels
 */
final class LabelsController
{
    /**
     * The labels dictionary (V32): every code the API returns (statuses, kinds, levels, types, units, roles,
     * permissions, modules …) with its phrase in the request language (Accept-Language: ar | en, else English, V28).
     * Screens never show a code: look it up here. The same body for every signed-in user; cache it per language.
     *
     * @response array{data: array<string, array<string, string>>}
     */
    public function index(LabelCatalog $catalog): JsonResponse
    {
        return response()->json(['data' => $catalog->dictionary(app()->getLocale())]);
    }
}
