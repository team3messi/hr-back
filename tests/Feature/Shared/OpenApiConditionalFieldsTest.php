<?php

declare(strict_types=1);

/*
 * Documentation only: a key a resource may omit (when() / MissingValue) is NOT required in the generated OpenAPI
 * document, also in multi-view resources (several returns in toArray(), documented as anyOf), where Scramble alone
 * kept it required (ConditionalResourceFields). Keys a view always sends stay required. Generated in-process.
 */

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;

/** @return array<string, mixed> */
function ocfDocument(): array
{
    static $document = null;

    if ($document === null) {
        ini_set('memory_limit', '2G');
        $document = json_decode((string) json_encode(app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API))), true);
    }

    return $document;
}

/** @return array<string, array<string, mixed>> the branches of a multi-view schema, by their `view` constant */
function ocfBranches(string $schema): array
{
    $branches = [];

    foreach (ocfDocument()['components']['schemas'][$schema]['anyOf'] ?? [] as $branch) {
        $branches[(string) ($branch['properties']['view']['const'] ?? '?')] = $branch;
    }

    return $branches;
}

it('documents a key a view omits conditionally as optional, in that view only', function () {
    $branches = ocfBranches('WarningResource');
    expect(array_keys($branches))->toEqualCanonicalizing(['full', 'employee', 'recommender']);

    $recommender = $branches['recommender'];
    expect($recommender['properties'])->toHaveKey('dismiss_reason')                       // documented …
        ->and($recommender['required'] ?? [])->not->toContain('dismiss_reason')           // … but optional (when())
        ->and($recommender['required'] ?? [])->toContain('view', 'employee_id', 'status'); // always-sent keys stay required

    expect($branches['full']['required'] ?? [])->toContain('dismiss_reason');              // the full view always sends it
});

it('keeps the generated document free of the internal MissingValue type', function () {
    expect(str_contains((string) json_encode(ocfDocument()), 'MissingValue'))->toBeFalse();
});
