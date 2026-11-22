<?php

declare(strict_types=1);

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Modules\Shared\OpenApi\ModuleTags;

/*
 * A1 (PHASE_10_PLAN §6c): the OpenAPI document is the frontend's generated client, so it must be fully typed. The spec is
 * generated IN-PROCESS (never a stale docs/openapi.json). Fails on:
 *  - a *Resource schema with no typed properties;
 *  - `additionalProperties: {}` (an untyped map) or an array without typed `items`, anywhere;
 *  - an anyOf / oneOf of 2+ object branches without `discriminator` (Shared\OpenApi\UnionDiscriminators adds it when
 *    each branch declares a distinct literal `view`);
 *  - an untyped 200 / 201 body (none, `{}` or a bare object); a file is documented as binary with its media type;
 *  - an operation without exactly ONE tag from the module list (Shared\OpenApi\ModuleTags).
 */

/** @return array<string, mixed> */
function w3OpenApi(): array
{
    static $document = null;

    if ($document === null) {
        ini_set('memory_limit', '2G');
        $document = json_decode((string) json_encode(app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API))), true);
    }

    return $document;
}

/** @param  array<string, list<string>>  $problems */
function w3OpenApiWalk(mixed $node, string $where, array &$problems): void
{
    if (! is_array($node)) {
        return;
    }

    if (array_key_exists('additionalProperties', $node) && ($node['additionalProperties'] === [] || $node['additionalProperties'] === true)) {
        $problems[$where][] = 'additionalProperties: {} (untyped map)';
    }

    if (($node['type'] ?? null) === 'array' && (! isset($node['items']) || $node['items'] === [])) {
        $problems[$where][] = 'array without typed items';
    }

    foreach (['anyOf', 'oneOf'] as $union) {
        $objects = array_filter((array) ($node[$union] ?? []), fn (mixed $b): bool => is_array($b) && (isset($b['$ref']) || ($b['type'] ?? null) === 'object'));

        if (count($objects) >= 2 && ! isset($node['discriminator']['propertyName'])) {
            $problems[$where][] = "{$union} of objects without a discriminator";
        }
    }

    foreach ($node as $child) {
        w3OpenApiWalk($child, $where, $problems);
    }
}

/** @return array<string, list<string>> location → problems */
function w3OpenApiProblems(): array
{
    $doc = w3OpenApi();
    $problems = [];

    foreach ((array) ($doc['components']['schemas'] ?? []) as $name => $schema) {
        $typed = ($schema['properties'] ?? []) !== [] || isset($schema['anyOf']) || isset($schema['oneOf']) || isset($schema['allOf']);

        if (str_ends_with((string) $name, 'Resource') && ! $typed) {
            $problems["schema {$name}"][] = 'no typed properties';
        }

        w3OpenApiWalk($schema, "schema {$name}", $problems);
    }

    foreach ((array) ($doc['paths'] ?? []) as $path => $operations) {
        foreach ((array) $operations as $method => $operation) {
            if (! is_array($operation) || ! isset($operation['responses'])) {
                continue;
            }

            $where = strtoupper((string) $method).' '.$path;

            foreach (['200', '201'] as $code) {
                $response = $operation['responses'][$code] ?? null;

                if (! is_array($response) || isset($response['$ref'])) {
                    continue;
                }

                $types = array_keys((array) ($response['content'] ?? []));
                $binary = array_filter((array) ($response['content'] ?? []), fn (mixed $c): bool => is_array($c) && (($c['schema']['format'] ?? null) === 'binary'));

                if ($binary !== [] && in_array('application/json', $types, true)) {
                    $problems[$where][] = "{$code} declares a file AND an inferred application/json body";
                }

                if (($response['content'] ?? []) === []) {
                    $problems[$where][] = "{$code} without a body schema";
                }

                foreach ((array) ($response['content'] ?? []) as $type => $content) {
                    $schema = $content['schema'] ?? null;
                    $bare = is_array($schema) && ($schema['type'] ?? null) === 'object' && ($schema['properties'] ?? []) === [] && ! is_array($schema['additionalProperties'] ?? null);

                    if ($schema === null || $schema === [] || $bare) {
                        $problems[$where][] = "{$code} untyped body ({$type})";
                    }

                    w3OpenApiWalk($schema, $where, $problems);
                }
            }
        }
    }

    return array_map(fn (array $list): array => array_values(array_unique($list)), $problems);
}

it('types every resource, map, array, union and response body', function () {
    $problems = w3OpenApiProblems();
    $lines = array_map(fn (string $where, array $list): string => "{$where}: ".implode(', ', $list), array_keys($problems), $problems);

    expect($lines)->toBe([], "A1: untyped OpenAPI schemas:\n".implode("\n", $lines));
});

it('gives every operation exactly one tag, a module tag', function () {
    $wrong = [];

    foreach ((array) (w3OpenApi()['paths'] ?? []) as $path => $operations) {
        foreach ((array) $operations as $method => $operation) {
            if (is_array($operation) && isset($operation['responses'])) {
                $tags = (array) ($operation['tags'] ?? []);

                if (count($tags) !== 1 || ! in_array($tags[0], ModuleTags::TAGS, true)) {
                    $wrong[] = strtoupper((string) $method)." {$path}: ".json_encode($tags);
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('collapses early-return unions and discriminates multi-view resources by `view`', function () {
    $schemas = (array) (w3OpenApi()['components']['schemas'] ?? []);

    expect($schemas['CircularResource']['properties']['abilities'] ?? [])->not->toHaveKey('anyOf')
        ->and($schemas['AttachmentResource']['discriminator'] ?? null)->toBe(['propertyName' => 'view']);
});
