<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Info residual, docs/security/audit-2026-11.md §8.3 #7 / §6.6 G-47 row). Target:
 * tests/Security/Platform/. G-47's CanonicalizeUuids lower-cases every UUID VALUE in route parameters, query, form and
 * JSON bodies, but not UUIDs used as array KEYS ({"scores": {"<UUID>": 3}}). No self-check reads ids from keys today,
 * so this is latent: the first endpoint that keys input by employee / criterion id reopens the G-47 bypass.
 * SAFE behaviour: after the api middleware group, a UUID that is an array key (at any depth, JSON and query) is
 * lower-case, exactly like a UUID value; non-UUID keys are untouched.
 * The test registers a throw-away echo route inside the `api` group for the duration of the test (no repo route).
 * Tagged test FAILS today: the upper-case key comes back unchanged.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Route::middleware('api')->match(['GET', 'POST'], 'api/v1/__info83-echo', fn (Request $request) => response()->json(['all' => $request->all()]));
});

it('Info §8.3 #7: a UUID used as an array key is canonicalized like a UUID value', function () {
    $upper = 'ABCDEF01-2345-4678-9ABC-DEF012345678';
    $lower = strtolower($upper);

    $json = $this->postJson('/api/v1/__info83-echo', ['scores' => [$upper => 3], 'nested' => ['by' => [$upper => ['x' => 1]]], 'Note' => 'keep'])
        ->assertOk()->json('all');
    expect(array_keys($json['scores']))->toBe([$lower])
        ->and(array_keys($json['nested']['by']))->toBe([$lower])
        ->and($json['Note'])->toBe('keep');

    $query = $this->getJson("/api/v1/__info83-echo?scores[{$upper}]=3")->assertOk()->json('all');
    expect(array_keys($query['scores']))->toBe([$lower]);
});

it('Info §8.3 #7 guard: UUID values are already canonicalized', function () {
    $upper = 'ABCDEF01-2345-4678-9ABC-DEF012345678';

    $json = $this->postJson('/api/v1/__info83-echo', ['ids' => [$upper], 'id' => $upper])->assertOk()->json('all');
    expect($json['ids'])->toBe([strtolower($upper)])->and($json['id'])->toBe(strtolower($upper));
});
