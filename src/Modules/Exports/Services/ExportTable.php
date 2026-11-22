<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Generator;
use RuntimeException;

/**
 * The flat rows of an export, buffered in a temporary JSON-lines file (an export may hold up to 50,000 rows) while
 * the columns are collected in first-seen order.
 */
final class ExportTable
{
    /** @var array<string, true> */
    private array $columns = [];

    private int $count = 0;

    /** @var resource */
    private $handle;

    private readonly string $path;

    public function __construct()
    {
        $path = tempnam(sys_get_temp_dir(), 'export-rows-');
        $handle = $path === false ? false : fopen($path, 'w+b');

        if ($path === false || $handle === false) {
            throw new RuntimeException('Cannot create the export buffer.');
        }

        $this->path = $path;
        $this->handle = $handle;
    }

    /** @param  array<string, scalar|null>  $row */
    public function add(array $row): void
    {
        foreach (array_keys($row) as $column) {
            $this->columns[$column] = true;
        }

        fwrite($this->handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
        $this->count++;
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @return list<string> */
    public function columns(): array
    {
        return array_map('strval', array_keys($this->columns));
    }

    /** @return Generator<int, array<mixed>> */
    public function rows(): Generator
    {
        rewind($this->handle);

        while (($line = fgets($this->handle)) !== false) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($row)) {
                yield $row;
            }
        }
    }

    public function discard(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}
