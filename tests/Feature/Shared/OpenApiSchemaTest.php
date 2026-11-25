<?php

declare(strict_types=1);

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Modules\Shared\OpenApi\ModuleTags;

/*
 * A1: the OpenAPI document is the frontend's generated client, so it must be fully typed. The spec is
 * generated IN-PROCESS (never a stale docs/openapi.json). Fails on:
 *  - a *Resource schema with no typed properties;
 *  - `additionalProperties: {}` (an untyped map) or an array without typed `items`, anywhere;
 *  - an anyOf / oneOf of 2+ object branches without `discriminator` (Shared\OpenApi\UnionDiscriminators adds it when
 *    each branch declares a distinct literal `view`);
 *  - an untyped 200 / 201 body (none, `{}` or a bare object); a file is documented as binary with its media type;
 *  - an operation without exactly ONE tag from the module list (Shared\OpenApi\ModuleTags);
 *  - R-1: a POST / PUT / PATCH that reads input (a FormRequest with rules, or `$request->…` reads in the controller
 *    method or a private helper it passes `$request` to) without a typed request body: no `requestBody`, a body
 *    without properties, or a property without a type.
 */

/** @return array<string, mixed> */
function openApiDocument(): array
{
    static $document = null;

    if ($document === null) {
        ini_set('memory_limit', '2G');
        $document = json_decode((string) json_encode(app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API))), true);
    }

    return $document;
}

/** @param  array<string, list<string>>  $problems */
function walkOpenApiNode(mixed $node, string $where, array &$problems): void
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
        walkOpenApiNode($child, $where, $problems);
    }
}

/** @return array<string, list<string>> location → problems */
function openApiProblems(): array
{
    $doc = openApiDocument();
    $problems = [];

    foreach ((array) ($doc['components']['schemas'] ?? []) as $name => $schema) {
        $typed = ($schema['properties'] ?? []) !== [] || isset($schema['anyOf']) || isset($schema['oneOf']) || isset($schema['allOf']);

        if (str_ends_with((string) $name, 'Resource') && ! $typed) {
            $problems["schema {$name}"][] = 'no typed properties';
        }

        walkOpenApiNode($schema, "schema {$name}", $problems);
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

                    walkOpenApiNode($schema, $where, $problems);
                }
            }
        }
    }

    return array_map(fn (array $list): array => array_values(array_unique($list)), $problems);
}

/** R-1: does the route's controller method read request input? */
function routeReadsInput(RouteDefinition $route): bool
{
    $uses = $route->getAction('uses');

    if (! is_string($uses)) {
        return false;
    }

    [$class, $method] = str_contains($uses, '@') ? explode('@', $uses, 2) : [$uses, '__invoke'];

    if (! class_exists($class) || ! method_exists($class, $method)) {
        return false;
    }

    $reflection = new ReflectionMethod($class, $method);

    foreach ($reflection->getParameters() as $parameter) {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), FormRequest::class)
            && method_exists($type->getName(), 'rules') && formRequestRulesOf($type->getName(), $route) !== []) {
            return true;
        }
    }

    $reads = '/\$request->(validate|validated|safe|input|string|str|boolean|integer|float|filled|has|hasAny|hasFile|file|all|only|except|date|enum|array|collect|post|json|exists|missing|get)\(/';
    $source = methodSourceOf($reflection);

    if (preg_match($reads, $source) === 1) {
        return true;
    }

    preg_match_all('/\$this->(\w+)\([^)]*\$request\b/', $source, $helpers);

    foreach (array_unique($helpers[1]) as $helper) {
        if (method_exists($class, $helper) && preg_match($reads, methodSourceOf(new ReflectionMethod($class, $helper))) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * The rules a FormRequest applies on THIS route (requests shared by several routes pick their rules by route name).
 * When they can't be computed outside a real request, the source decides (any `=>` in rules() counts as input).
 *
 * @param  class-string<FormRequest>  $class
 * @return array<array-key, mixed>
 */
function formRequestRulesOf(string $class, RouteDefinition $route): array
{
    $request = $class::create('/'.$route->uri(), 'POST');
    $request->setRouteResolver(fn (): RouteDefinition => $route);
    $request->setContainer(app());

    $rules = [$request, 'rules'];

    if (! is_callable($rules)) {
        return [];
    }

    try {
        return (array) app()->call($rules);
    } catch (Throwable) {
        return str_contains(methodSourceOf(new ReflectionMethod($class, 'rules')), '=>') ? ['?' => 'unknown'] : [];
    }
}

function methodSourceOf(ReflectionMethod $method): string
{
    $lines = file((string) $method->getFileName()) ?: [];

    return implode('', array_slice($lines, (int) $method->getStartLine() - 1, (int) $method->getEndLine() - (int) $method->getStartLine() + 1));
}

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed> the schema with a top-level `$ref` resolved
 */
function resolveSchemaRef(array $schema): array
{
    $ref = $schema['$ref'] ?? null;

    if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
        return (array) (openApiDocument()['components']['schemas'][substr($ref, strlen('#/components/schemas/'))] ?? []);
    }

    return $schema;
}

/** @return list<string> R-1: POST / PUT / PATCH operations that read input without a typed request body */
function untypedRequestBodies(): array
{
    $paths = (array) (openApiDocument()['paths'] ?? []);
    $problems = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH']) as $method) {
            $path = '/'.substr($route->uri(), strlen('api/v1/'));
            $operation = $paths[$path][strtolower($method)] ?? null;

            if (! is_array($operation) || ! routeReadsInput($route)) {
                continue;
            }

            $where = "{$method} {$path}";
            $content = (array) ($operation['requestBody']['content'] ?? []);

            if ($content === []) {
                $problems[] = "{$where}: reads input but documents no request body";

                continue;
            }

            foreach ($content as $type => $media) {
                $schema = resolveSchemaRef((array) ($media['schema'] ?? []));
                $properties = (array) ($schema['properties'] ?? []);

                if ($properties === [] && ! isset($schema['anyOf']) && ! isset($schema['oneOf']) && ! isset($schema['allOf'])) {
                    $problems[] = "{$where}: request body ({$type}) without typed properties";
                }

                foreach ($properties as $name => $property) {
                    $typed = is_array($property) && array_intersect(array_keys($property), ['type', '$ref', 'anyOf', 'oneOf', 'allOf', 'enum', 'const']) !== [];

                    if (! $typed) {
                        $problems[] = "{$where}: request body field `{$name}` has no type";
                    }
                }
            }
        }
    }

    return array_values(array_unique($problems));
}

it('types every resource, map, array, union and response body', function () {
    $problems = openApiProblems();
    $lines = array_map(fn (string $where, array $list): string => "{$where}: ".implode(', ', $list), array_keys($problems), $problems);

    expect($lines)->toBe([], "A1: untyped OpenAPI schemas:\n".implode("\n", $lines));
});

it('documents a typed request body on every POST / PUT / PATCH that reads input (R-1)', function () {
    $problems = untypedRequestBodies();

    expect($problems)->toBe([], "R-1: untyped request bodies:\n".implode("\n", $problems));
});

it('gives every operation exactly one tag, a module tag', function () {
    $wrong = [];

    foreach ((array) (openApiDocument()['paths'] ?? []) as $path => $operations) {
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
    $schemas = (array) (openApiDocument()['components']['schemas'] ?? []);

    expect($schemas['CircularResource']['properties']['abilities'] ?? [])->not->toHaveKey('anyOf')
        ->and($schemas['AttachmentResource']['discriminator'] ?? null)->toBe(['propertyName' => 'view']);
});
