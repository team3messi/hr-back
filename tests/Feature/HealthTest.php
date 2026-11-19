<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('responds on the health endpoint', function () {
    $this->get('/up')->assertOk();
});

it('returns JSON at the root instead of a web page', function () {
    $this->getJson('/')
        ->assertOk()
        ->assertJsonStructure(['name', 'api', 'health']);
});

it('runs feature tests against the PostgreSQL test database', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toStartWith('hr_test') // hr_test, or hr_test_test_N per parallel process
        ->and(DB::scalar('select 1'))->toBe(1);
});
