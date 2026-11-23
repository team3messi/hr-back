<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test suites
|--------------------------------------------------------------------------
|
| Feature:      API endpoints, workflows and business logic against PostgreSQL
|               (hr_test) using Laravel factories. This is where most tests live.
| Unit:         only where helpful (pure calculations). Bound to the Laravel
|               TestCase so helpers and facades are available when needed.
| Architecture: lightweight conventions (see tests/Architecture).
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

// Security: exploit tests from the independent audit (docs/security/audit-2026-11.md). A test tagged 'security-spec' asserts the SAFE
// behaviour of an open finding, so it fails until the finding is fixed; the normal gate excludes that group, and
// `composer test:security` runs it. When a finding is fixed, its test loses the tag and joins the normal gate.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Security');
