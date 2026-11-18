<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test suites
|--------------------------------------------------------------------------
|
| Unit:         pure PHP (Domain + Application with in-memory adapters).
|               Deliberately NOT bound to the Laravel TestCase: unit tests must
|               run without booting the framework or touching a database.
| Feature:      Laravel TestCase + RefreshDatabase against PostgreSQL (hr_test).
| Architecture: hexagonal layer rules (see tests/Architecture).
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');
