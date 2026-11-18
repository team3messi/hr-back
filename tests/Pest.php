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
