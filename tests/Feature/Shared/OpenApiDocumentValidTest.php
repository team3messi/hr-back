<?php

declare(strict_types=1);

/*
 * The OpenAPI document is valid OpenAPI 3.1 where client generators (orval) are strict: every parameter has a name and
 * a known `in`, a path parameter is required and appears in its path, no operation repeats a parameter, and every
 * internal $ref resolves. Checked on the document generated NOW (in-process) and on the committed docs/openapi.json.
 * Regression: Scramble read AttachmentStore::rules() as query parameters "", "1", "2" (an action parameter whose class
 * has rules() is taken for a Form Request).
 */

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;

/** @return array<string, mixed> */
function oavGenerated(): array
{
    static $document = null;

    if ($document === null) {
        ini_set('memory_limit', '2G');
        $document = json_decode((string) json_encode(app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API))), true);
    }

    return $document;
}

/**
 * @param  array<string, mixed>  $doc
 * @return mixed the node a "#/..." reference points to (null when it does not resolve)
 */
function oavResolve(array $doc, string $ref): mixed
{
    if (! str_starts_with($ref, '#/')) {
        return null;
    }

    $node = $doc;

    foreach (explode('/', substr($ref, 2)) as $part) {
        $part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));

        if (! is_array($node) || ! array_key_exists($part, $node)) {
            return null;
        }

        $node = $node[$part];
    }

    return $node;
}

/**
 * @param  array<string, mixed>  $doc
 * @return list<string> the problems found
 */
function oavProblems(array $doc): array
{
    $problems = [];

    if (! is_string($doc['openapi'] ?? null) || ! str_starts_with($doc['openapi'], '3.1.')) {
        $problems[] = 'openapi is not 3.1.x';
    }

    // Every internal $ref resolves.
    $walk = function (mixed $node, string $at) use (&$walk, $doc, &$problems): void {
        if (! is_array($node)) {
            return;
        }

        if (isset($node['$ref']) && is_string($node['$ref']) && oavResolve($doc, $node['$ref']) === null) {
            $problems[] = "{$at}: unresolved \$ref {$node['$ref']}";
        }

        foreach ($node as $key => $child) {
            $walk($child, "{$at}/{$key}");
        }
    };
    $walk($doc, '#');

    foreach (($doc['paths'] ?? []) as $path => $item) {
        if (! is_array($item)) {
            continue;
        }

        $shared = is_array($item['parameters'] ?? null) ? $item['parameters'] : [];

        foreach (['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'] as $method) {
            if (! is_array($item[$method] ?? null)) {
                continue;
            }

            $seen = [];
            $parameters = [...$shared, ...(is_array($item[$method]['parameters'] ?? null) ? $item[$method]['parameters'] : [])];

            foreach ($parameters as $i => $parameter) {
                $at = strtoupper($method)." {$path} parameter #{$i}";
                $parameter = is_array($parameter) && isset($parameter['$ref']) && is_string($parameter['$ref']) ? oavResolve($doc, $parameter['$ref']) : $parameter;

                if (! is_array($parameter)) {
                    continue; // reported by the $ref walk
                }

                $name = $parameter['name'] ?? null;
                $in = $parameter['in'] ?? null;

                if (! is_string($name) || $name === '' || preg_match('/^\d+$/', $name) === 1) {
                    $problems[] = "{$at}: missing or bogus name ".json_encode($name);
                }

                if (! in_array($in, ['query', 'header', 'path', 'cookie'], true)) {
                    $problems[] = "{$at}: missing or unknown `in` ".json_encode($in);
                }

                if ($in === 'path' && (($parameter['required'] ?? false) !== true || ! str_contains((string) $path, '{'.$name.'}'))) {
                    $problems[] = "{$at}: path parameter `{$name}` not required or not in the path";
                }

                $key = $in.':'.(is_string($name) ? $name : '');

                if (isset($seen[$key])) {
                    $problems[] = "{$at}: duplicate parameter {$key}";
                }

                $seen[$key] = true;
            }
        }
    }

    return $problems;
}

it('generates a valid OpenAPI 3.1 document (parameters named and placed, every $ref resolves)', function () {
    expect(oavProblems(oavGenerated()))->toBe([]);
});

it('commits a valid docs/openapi.json', function () {
    $file = base_path('docs/openapi.json');
    expect(is_file($file))->toBeTrue('docs/openapi.json is missing');
    $doc = json_decode((string) file_get_contents($file), true);
    expect($doc)->toBeArray()
        ->and(oavProblems($doc))->toBe([]);
});
