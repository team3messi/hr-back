<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Carbon\CarbonImmutable;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StoreImportRowStatus;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreImportRow;
use Modules\Store\Models\StoreItem;

/** The validation result of one row while StoreImportValidator works (internal). */
final class RowOutcome
{
    /** Message code → the row status it causes (absent = information only). */
    private const array LEVELS = [
        'needs_choice' => StoreImportRowStatus::NeedsChoice,
        'warning' => StoreImportRowStatus::Warning,
        'error' => StoreImportRowStatus::Error,
    ];

    /** @var list<array{code: string, params: array<string, string|int>, level: string}> */
    public array $messages = [];

    /** @var list<array{id: string, employee_number: string, name: string}>|null */
    public ?array $candidates = null;

    public bool $skipped = false;

    // Items sheet.
    public ?StoreItem $existing = null;

    public ?string $categoryName = null;

    public ?StoreUnit $unit = null;

    public ?StoreItemKind $kind = null;

    public ?bool $trackSerials = null;

    public ?string $minStock = null;

    public ?string $notes = null;

    public ?string $openingQuantity = null;

    public ?CarbonImmutable $openingOn = null;

    // Handovers sheet.
    public ?string $itemId = null;

    public ?int $itemRow = null;

    public ?string $quantity = null;

    public ?CarbonImmutable $date = null;

    public ?RecipientType $recipientType = null;

    public ?string $recipientId = null;

    public ?string $receivedBy = null;

    public function __construct(public readonly StoreImportRow $row) {}

    /** @param  array<string, string|int>  $params */
    public function error(string $code, array $params = []): void
    {
        $this->add('error', $code, $params);
    }

    /** @param  array<string, string|int>  $params */
    public function warning(string $code, array $params = []): void
    {
        $this->add('warning', $code, $params);
    }

    /** @param  array<string, string|int>  $params */
    public function choice(string $code, array $params = []): void
    {
        $this->add('needs_choice', $code, $params);
    }

    /** @param  array<string, string|int>  $params */
    public function info(string $code, array $params = []): void
    {
        $this->add('info', $code, $params);
    }

    /** @param  array<string, string|int>  $params */
    public function skip(string $code, array $params = []): void
    {
        $this->skipped = true;
        $this->add('info', $code, $params);
    }

    public function hasErrors(): bool
    {
        return in_array('error', array_column($this->messages, 'level'), true);
    }

    public function status(): StoreImportRowStatus
    {
        if ($this->skipped) {
            return StoreImportRowStatus::Skipped;
        }

        $levels = array_column($this->messages, 'level');

        foreach (['error', 'needs_choice', 'warning'] as $level) {
            if (in_array($level, $levels, true)) {
                return self::LEVELS[$level];
            }
        }

        return StoreImportRowStatus::Ok;
    }

    /** @return list<array{code: string, params: array<string, string|int>}> */
    public function storedMessages(): array
    {
        return array_map(fn (array $m): array => ['code' => $m['code'], 'params' => $m['params']], $this->messages);
    }

    /** @param  array<string, string|int>  $params */
    private function add(string $level, string $code, array $params): void
    {
        $this->messages[] = ['code' => $code, 'params' => $params, 'level' => $level];
    }
}
