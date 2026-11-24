<?php

declare(strict_types=1);

/*
 * SECURITY PROBE L-ARR1 (Low; found by the BE-03 re-verification sweep, security review, 2026-11-24; not caused by
 * BE-03). An array sent where a string is expected must answer 422, never 500. Today three routes crash before
 * validation finishes:
 *  - POST auth/change-password: current_password as an array → password_verify() TypeError (the current_password rule
 *    runs on a non-string);
 *  - POST letter-templates and POST circulars: $this->string(...) in prepareForValidation on an array → "Array to
 *    string conversion".
 * With debug off the 500 leaks nothing, but it is noise in the error logs and a crash path on user input.
 * Fixed 2026-11-24 (untagged): spec passes; bypass review deferred to the final security review (owner).
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = CoreWorld::build();
    config(['app.debug' => false]);
});

it('L-ARR1: array-typed fields answer 422, never 500', function (string $who, string $uri, array $body) {
    Sanctum::actingAs($this->w->{$who}->fresh());
    $r = $this->postJson($uri, $body);

    expect($r->status())->toBe(422, "L-ARR1: POST {$uri} with array fields answered ".$r->status());
})->with([
    'change password' => ['employee', '/api/v1/auth/change-password', ['current_password' => ['x' => ['y']], 'password' => ['x' => ['y']]]],
    'letter template' => ['hr', '/api/v1/letter-templates', ['kind' => ['x'], 'name_ar' => ['x'], 'name_en' => ['x'], 'body_ar' => ['x'], 'body_en' => ['x']]],
    'circular' => ['hr', '/api/v1/circulars', ['scope' => ['x'], 'title' => ['x'], 'body' => ['x']]],
]);
