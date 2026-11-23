<?php

declare(strict_types=1);

namespace Modules\Correspondence\Services;

use Modules\Correspondence\Models\Correspondence;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Every change of a letter is audited; a CONFIDENTIAL letter's content (subject, summary, counterparty, external
 * reference, comment bodies, file names) never reaches the audit log: only a "[confidential]" mark (master, 2026-11-23).
 * For other letters the AuditLogResource hides the free-text values from non-HR readers.
 */
final readonly class CorrespondenceAudit
{
    public const string MASK = '[confidential]';

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  array<string, mixed>  $meta
     */
    public function record(AuditAction $action, Correspondence $letter, ?array $old = null, ?array $new = null, array $meta = [], bool $confidential = false): void
    {
        $mask = $confidential || $letter->is_confidential;

        $this->audit->record($action, $letter, $this->mask($old, $mask), $this->mask($new, $mask), $mask ? $this->mask($meta, true) ?? [] : $meta);
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function mask(?array $values, bool $mask): ?array
    {
        if ($values === null || ! $mask) {
            return $values;
        }

        foreach ($values as $key => $value) {
            if (in_array($key, [...Correspondence::CONTENT, 'body', 'original_name'], true) && $value !== null) {
                $values[$key] = self::MASK;
            }
        }

        return $values;
    }
}
