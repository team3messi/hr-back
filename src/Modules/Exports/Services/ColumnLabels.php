<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Illuminate\Support\Facades\Lang;

/**
 * Column titles in the requester's language: each `a.b` segment is translated (lang/{ar,en}/exports.php `columns`),
 * an unknown segment keeps its API name.
 */
final class ColumnLabels
{
    /**
     * @param  list<string>  $columns
     * @return array<string, string>
     */
    public function for(array $columns, string $locale): array
    {
        $labels = [];

        foreach ($columns as $column) {
            $parts = array_map(function (string $segment) use ($locale): string {
                $key = 'exports.columns.'.$segment;

                if (! Lang::has($key, $locale, false)) {
                    return $segment;
                }

                $text = __($key, [], $locale);

                return is_string($text) ? $text : $segment;
            }, explode('.', $column));

            $labels[$column] = implode(' / ', $parts);
        }

        return $labels;
    }
}
