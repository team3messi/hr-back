<?php

declare(strict_types=1);

namespace Modules\Shared\Actions;

use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Records that the signed-in user opened a page of the app (`page_viewed`, meta `path`). The path has no query string
 * or fragment. Pages about complaints keep only their area (`/complaints`): which complaint was opened must never
 * reach the audit log (the complaints' own access log has it).
 */
final readonly class RecordPageView
{
    /** Areas whose ids never enter the audit log. */
    private const array CONFIDENTIAL_PREFIXES = ['/complaints', '/complaint-oversight', '/complaint-access-logs'];

    public function __construct(private AuditLogger $audit) {}

    public function handle(string $path): void
    {
        $this->audit->record(AuditAction::PageViewed, meta: ['path' => self::normalize($path)]);
    }

    public static function normalize(string $path): string
    {
        $path = strtok($path, '?#') ?: '/';
        $path = '/'.ltrim($path, '/');
        $path = $path === '/' ? $path : rtrim($path, '/');

        foreach (self::CONFIDENTIAL_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return $prefix;
            }
        }

        return mb_substr($path, 0, 300);
    }
}
