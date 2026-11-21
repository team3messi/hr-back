<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-14). Target area: tests/Security/Identity/.
 * Fix reviewed: Login.php:50 keys the IP-wide limiter on the exact address ('login-ip:'.$ip, 30 failures/min).
 * A single IPv6 client owns a whole /64 (2^64 addresses): rotating the source address inside its own prefix gives
 * every guess a fresh key, so spraying is never throttled and every failure still writes an audit_logs row
 * (Login.php:98), so the log grows without bound again.
 * Safe: the IP-wide key groups IPv6 addresses by /64 (or similar), so 40 sprayed guesses from one /64 end in 429.
 */

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

it('G-14 bypass: spraying from one IPv6 /64 with rotating addresses is throttled', function () {
    $last = 0;
    for ($i = 1; $i <= 40; $i++) {
        $last = $this->withServerVariables(['REMOTE_ADDR' => sprintf('2001:db8:1:2::%x', $i)])
            ->postJson('/api/v1/auth/login', ['login' => "user{$i}@spray.test", 'password' => 'Winter2026!'])->status();
    }
    expect($last)->toBe(429);
});
