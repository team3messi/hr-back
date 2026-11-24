<?php

declare(strict_types=1);

namespace Modules\HrImports\Services;

use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Enums\HrImportRowStatus;
use Modules\HrImports\Models\HrImportRow;

/**
 * Collects one row's problems while a kind validates it, then sets the row's status:
 *  - the uploader chose skip → skipped (nothing applied);
 *  - any error → error;
 *  - the row only repeats what is stored (unchanged) → skipped;
 *  - a conflict the choice does not settle → needs_choice (update settles only an `updatable` conflict);
 *  - otherwise ok.
 * Messages are {code, params, message} in the request language (lang hr_import.rows.<code>).
 */
final class RowCheck
{
    /** @var list<array{code: string, params: array<string, string|int>, message: string}> */
    private array $messages = [];

    private bool $failed = false;

    private bool $unchanged = false;

    /** @var list<array<string, mixed>> */
    private array $conflicts = [];

    public function __construct(public readonly HrImportRow $row) {}

    /** @param  array<string, string|int>  $params */
    public function error(string $code, array $params = []): void
    {
        $this->failed = true;
        $this->messages[] = self::message($code, $params);
    }

    /**
     * A conflict with existing data the uploader must settle (skip, or update when $updatable).
     *
     * @param  array<string, string|int|bool|null>  $details  e.g. the existing record's id (never sensitive values)
     * @param  array<string, string|int>  $params
     */
    public function conflict(string $type, bool $updatable, array $details = [], array $params = []): void
    {
        $this->conflicts[] = ['type' => $type, 'updatable' => $updatable, ...$details];
        $this->messages[] = self::message('conflict_'.$type, $params);
    }

    /** The row only repeats what is already stored: nothing to apply, nothing to choose (skipped). */
    public function unchanged(string $code): void
    {
        $this->unchanged = true;
        $this->messages[] = self::message($code, []);
    }

    public function hasErrors(): bool
    {
        return $this->failed;
    }

    /** The row's conflict of this type, if any. */
    public function hasConflict(string $type): bool
    {
        return array_filter($this->conflicts, fn (array $c): bool => $c['type'] === $type) !== [];
    }

    /** Whether the uploader chose to update the existing record this row names. */
    public function updates(): bool
    {
        return $this->row->choice === HrImportChoice::Update;
    }

    /** Sets status, messages and conflict on the row (not saved). */
    public function finish(): void
    {
        $choice = $this->row->choice;
        $unsettled = array_filter($this->conflicts, fn (array $c): bool => ! ($choice === HrImportChoice::Update && $c['updatable'] === true));

        $status = match (true) {
            $choice === HrImportChoice::Skip => HrImportRowStatus::Skipped,
            $this->failed => HrImportRowStatus::Error,
            $this->unchanged => HrImportRowStatus::Skipped,
            $unsettled !== [] => HrImportRowStatus::NeedsChoice,
            default => HrImportRowStatus::Ok,
        };

        $this->row->forceFill([
            'status' => $status,
            'messages' => $this->messages === [] ? null : $this->messages,
            'conflict' => $this->conflicts === [] ? null : ['items' => $this->conflicts, 'updatable' => array_filter($this->conflicts, fn (array $c): bool => $c['updatable'] === true) !== []],
        ]);
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array{code: string, params: array<string, string|int>, message: string}
     */
    private static function message(string $code, array $params): array
    {
        $text = __('hr_import.rows.'.$code, $params);

        return ['code' => $code, 'params' => $params, 'message' => is_string($text) ? $text : $code];
    }
}
