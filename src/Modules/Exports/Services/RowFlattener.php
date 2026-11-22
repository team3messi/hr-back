<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

/**
 * Turns one list row (the Resource's JSON) into flat rows of `a.b` columns. A nested list of objects (e.g. a team
 * member's balances) becomes one row per item, repeating the parent's columns; a list of plain values is joined.
 * UI-only data (`abilities` flags) is dropped. Values the Resource did not send are simply absent.
 */
final class RowFlattener
{
    /** Keys never exported (UI flags, not data). */
    private const array DROPPED = ['abilities'];

    /** Guard against a combinatorial explosion of nested lists. */
    private const int MAX_ROWS_PER_ITEM = 1000;

    /**
     * @param  array<mixed>  $row
     * @return list<array<string, scalar|null>>
     */
    public function flatten(array $row): array
    {
        return array_slice($this->expand($row, ''), 0, self::MAX_ROWS_PER_ITEM);
    }

    /**
     * @param  array<mixed>  $row
     * @return list<array<string, scalar|null>>
     */
    private function expand(array $row, string $prefix): array
    {
        $rows = [$this->scalars($row, $prefix)];

        foreach ($this->lists($row, $prefix) as $column => $items) {
            $next = [];

            foreach ($rows as $base) {
                foreach ($items as $item) {
                    foreach ($this->expand($item, $column.'.') as $sub) {
                        $next[] = $base + $sub;

                        if (count($next) >= self::MAX_ROWS_PER_ITEM) {
                            break 3;
                        }
                    }
                }
            }

            $rows = $next;
        }

        return $rows;
    }

    /**
     * Scalar leaves (nested objects included, lists of objects excluded).
     *
     * @param  array<mixed>  $row
     * @return array<string, scalar|null>
     */
    private function scalars(array $row, string $prefix): array
    {
        $flat = [];

        foreach ($row as $key => $value) {
            if (in_array($key, self::DROPPED, true)) {
                continue;
            }

            $column = $prefix.$key;

            if (! is_array($value)) {
                $flat[$column] = is_scalar($value) ? $value : null;
            } elseif (! array_is_list($value)) {
                $flat += $this->scalars($value, $column.'.');
            } elseif (! self::hasObjects($value)) {
                $flat[$column] = implode(', ', array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value));
            }
        }

        return $flat;
    }

    /**
     * Lists of objects, keyed by their column prefix (also inside nested objects).
     *
     * @param  array<mixed>  $row
     * @return array<string, list<array<mixed>>>
     */
    private function lists(array $row, string $prefix): array
    {
        $found = [];

        foreach ($row as $key => $value) {
            if (! is_array($value) || in_array($key, self::DROPPED, true)) {
                continue;
            }

            $column = $prefix.$key;

            if (! array_is_list($value)) {
                $found += $this->lists($value, $column.'.');
            } elseif (self::hasObjects($value)) {
                $found[$column] = array_values(array_filter($value, 'is_array'));
            }
        }

        return $found;
    }

    /** @param  list<mixed>  $values */
    private static function hasObjects(array $values): bool
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                return true;
            }
        }

        return false;
    }
}
