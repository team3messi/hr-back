<?php

declare(strict_types=1);

/*
 * BYPASS PROBE H-22 (slave1 re-verify) — configuration hardening. Asserts the SAFE behaviour.
 * Fix: ComplaintCrypt refuses a key that is a byte-for-byte STRING copy of APP_KEY
 * (src/Modules/Complaints/Services/ComplaintCrypt.php:53 `$key === config('app.key')`); hr:production-check does the same
 * string compare (src/Modules/Shared/Console/ProductionCheckCommand.php:~80). PHP's strict base64_decode accepts a
 * missing "=" pad and embedded spaces, so "base64:<APP_KEY body without =>" is a different STRING but the SAME key: APP_KEY
 * then decrypts every complaint again. Same for a key equal to one of APP_PREVIOUS_KEYS (Laravel's Crypt tries them).
 * Safe: compare the DECODED bytes against APP_KEY and app.previous_keys and refuse.
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Services\ComplaintCrypt;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    expect((string) config('app.key'))->toStartWith('base64:');
});

it('H-22 bypass: an unpadded alias of APP_KEY is refused as the complaints key', function () {
    config(['hr.complaints.key' => rtrim((string) config('app.key'), '=')]);

    expect(fn () => app(ComplaintCrypt::class)->encryptString('secret'))->toThrow(RuntimeException::class);
});

it('H-22 bypass: a previous APP key is refused as the complaints key', function () {
    $previous = 'base64:'.base64_encode(random_bytes(32));
    config(['app.previous_keys' => [$previous], 'hr.complaints.key' => $previous]);

    expect(fn () => app(ComplaintCrypt::class)->encryptString('secret'))->toThrow(RuntimeException::class);
});
