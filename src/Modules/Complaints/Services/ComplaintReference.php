<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * An OPAQUE per-complaint reference for the Deputy CEO's access-log oversight (V15): stable (entries of one complaint
 * group together) but neither sequential nor time-revealing, unlike the UUID v7 id and the CMP- number. HMAC-SHA256 of
 * the complaint id with a key derived from APP_KEY (truncated to 32 hex characters).
 */
final class ComplaintReference
{
    public function of(string $complaintId): string
    {
        return substr(hash_hmac('sha256', $complaintId, $this->key()), 0, 32);
    }

    /** The complaint id behind a reference, or null (an unknown reference). */
    public function resolve(string $reference): ?string
    {
        foreach (DB::table('complaints')->pluck('id') as $id) {
            if (is_string($id) && hash_equals($this->of($id), strtolower($reference))) {
                return $id;
            }
        }

        return null;
    }

    private function key(): string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new RuntimeException('APP_KEY is required for complaint references.');
        }

        return hash_hmac('sha256', 'complaint-access-log-oversight', $appKey, true);
    }
}
