<?php

declare(strict_types=1);

use HR\Shared\Domain\Exceptions\InvalidIdentifier;
use HR\Shared\Domain\Identity\Identifier;

final class SampleId extends Identifier {}

final class OtherSampleId extends Identifier {}

it('generates a valid RFC 9562 UUID v7', function () {
    $id = SampleId::generate()->toString();

    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('generates unique identifiers', function () {
    $ids = array_map(fn () => SampleId::generate()->toString(), range(1, 1000));

    expect(array_unique($ids))->toHaveCount(1000);
});

it('generates time-ordered identifiers', function () {
    $first = SampleId::generate()->toString();
    usleep(2000);
    $second = SampleId::generate()->toString();

    expect(strcmp($first, $second))->toBeLessThan(0);
});

it('embeds the current time in milliseconds', function () {
    $before = (int) floor(microtime(true) * 1000);
    $id = SampleId::generate()->toString();
    $after = (int) floor(microtime(true) * 1000);

    $embeddedMs = hexdec(str_replace('-', '', substr($id, 0, 13)));

    expect($embeddedMs)->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual($after);
});

it('round-trips through a string and normalizes case', function () {
    $id = SampleId::generate();

    expect(SampleId::fromString(strtoupper($id->toString()))->equals($id))->toBeTrue()
        ->and((string) $id)->toBe($id->toString());
});

it('rejects values that are not UUID v7', function (string $value) {
    SampleId::fromString($value);
})->throws(InvalidIdentifier::class)->with([
    'empty' => '',
    'garbage' => 'not-a-uuid',
    'uuid v4' => '550e8400-e29b-41d4-a716-446655440000',
    'bad variant' => '01890a5d-ac96-774b-7cb4-b7d6d6c9b8a1',
    'missing hyphens' => '01890a5dac96774bbcb4b7d6d6c9b8a1',
]);

it('treats identifiers of different entity types as not equal', function () {
    $value = SampleId::generate()->toString();

    expect(SampleId::fromString($value)->equals(OtherSampleId::fromString($value)))->toBeFalse()
        ->and(SampleId::fromString($value)->equals(SampleId::fromString($value)))->toBeTrue();
});
