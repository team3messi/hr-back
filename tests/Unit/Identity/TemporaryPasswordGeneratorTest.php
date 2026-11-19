<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Modules\Identity\Services\TemporaryPasswordGenerator;

it('always generates passwords that satisfy the password rules', function () {
    $generator = new TemporaryPasswordGenerator;

    foreach (range(1, 200) as $_) {
        $password = $generator->generate();

        expect(Validator::make(['p' => $password], ['p' => Password::defaults()])->passes())->toBeTrue()
            ->and(strlen($password))->toBe(12);
    }
});

it('generates different passwords each time', function () {
    $generator = new TemporaryPasswordGenerator;

    expect(collect(range(1, 100))->map(fn () => $generator->generate())->unique())->toHaveCount(100);
});
