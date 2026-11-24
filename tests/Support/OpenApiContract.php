<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Contract check of every JSON response the feature and security tests produce against docs/openapi.json (OpenAPI
 * 3.1 = JSON Schema 2020-12): the operation is found by the matched route URI + method, then the status, then the
 * `application/json` schema ($refs resolved inside the document), and the body is validated with opis/json-schema.
 *
 * Opt-in while the mismatches are being fixed: active only when OPENAPI_CONTRACT is set.
 *  - OPENAPI_CONTRACT=report: each mismatch is appended as one JSON line to OPENAPI_CONTRACT_REPORT (a file path);
 *  - OPENAPI_CONTRACT=fail: a mismatch fails the test.
 * OPENAPI_CONTRACT_SPEC overrides the document (default docs/openapi.json). Server errors (5xx) are skipped: they are
 * not part of the contract, and each test asserts its own status anyway.
 */
final class OpenApiContract
{
    private const string BASE_URI = 'https://contract.hr.test/openapi.json';

    private const string API_PREFIX = 'api/v1/';

    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

    private static ?Validator $validator = null;

    /** @var array<string, string|null> route template (params blanked) + method → OpenAPI path key */
    private static array $paths = [];

    public static function mode(): ?string
    {
        $mode = getenv('OPENAPI_CONTRACT');

        return in_array($mode, ['report', 'fail'], true) ? $mode : null;
    }

    /**
     * Checks one response. Returns the mismatch (null when it conforms, or when the response is out of scope: not
     * JSON, not under /api/v1, no matched route).
     *
     * @return array{kind: string, method: string, path: string, status: int, detail: string}|null
     */
    public static function check(Request $request, Response $response): ?array
    {
        $route = $request->route();
        $contentType = (string) $response->headers->get('Content-Type');

        if (! $route instanceof Route || ! str_starts_with($route->uri(), self::API_PREFIX) || ! str_contains($contentType, 'json')) {
            return null;
        }

        // 5xx are not part of the contract (server errors are never documented); every test still asserts its own
        // status, so an unexpected 500 fails that test anyway.
        if ($response->getStatusCode() >= 500) {
            return null;
        }

        $method = strtolower($request->getMethod());
        $status = $response->getStatusCode();
        $path = self::pathKey('/'.substr($route->uri(), strlen(self::API_PREFIX)), $method);
        $fail = fn (string $kind, string $detail): array => ['kind' => $kind, 'method' => strtoupper($method), 'path' => $path ?? '/'.substr($route->uri(), strlen(self::API_PREFIX)), 'status' => $status, 'detail' => $detail];

        if ($path === null) {
            return $fail('unknown_operation', 'no operation in the document for this route and method');
        }

        $spec = self::spec();
        $responses = $spec['paths'][$path][$method]['responses'] ?? [];
        $key = array_key_exists((string) $status, $responses) ? (string) $status : (array_key_exists('default', $responses) ? 'default' : null);

        if ($key === null) {
            return $fail('unknown_status', 'documented: '.implode(', ', array_map('strval', array_keys($responses))));
        }

        $pointer = '/paths/'.self::escape($path).'/'.$method.'/responses/'.self::escape($key);
        $object = $responses[$key];

        // A response object may itself be a $ref (#/components/responses/X).
        for ($i = 0; is_array($object) && isset($object['$ref']) && is_string($object['$ref']) && $i < 5; $i++) {
            $pointer = substr($object['$ref'], 1);
            $object = self::at($pointer);
        }

        if (! is_array($object) || ! isset($object['content']['application/json']['schema'])) {
            $body = (string) $response->getContent();

            return $body === '' || $body === '{}' || $body === 'null' ? null : $fail('missing_schema', 'no application/json schema for this status');
        }

        try {
            $data = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);
            // A JSON pointer in a URI fragment is percent-encoded per segment (RFC 6901 §6): `{param}` is not URI-safe.
            $fragment = implode('/', array_map('rawurlencode', explode('/', $pointer.'/content/application~1json/schema')));
            $result = self::validator()->validate($data, self::BASE_URI.'#'.$fragment);
        } catch (Throwable $e) {
            $where = method_exists($e, 'getSchemaInfo') ? ' at '.(string) ($e->getSchemaInfo()?->path() ? implode('/', $e->getSchemaInfo()->path()) : '') : '';

            return $fail('check_error', mb_substr(class_basename($e).': '.$e->getMessage().$where, 0, 300));
        }

        if ($result->isValid()) {
            return null;
        }

        $error = $result->error();

        return $fail('body_mismatch', $error instanceof ValidationError ? self::describe($error) : 'invalid');
    }

    /** Called for every test response: records (report mode) or fails (fail mode) a mismatch. */
    public static function handle(Request $request, Response $response, string $test): void
    {
        $mode = self::mode();

        if ($mode === null) {
            return;
        }

        $mismatch = self::check($request, $response);

        if ($mismatch === null) {
            return;
        }

        if ($mode === 'fail') {
            throw new AssertionFailedError("OpenAPI contract: {$mismatch['kind']} {$mismatch['method']} {$mismatch['path']} {$mismatch['status']}: {$mismatch['detail']}");
        }

        $file = getenv('OPENAPI_CONTRACT_REPORT');

        if (is_string($file) && $file !== '') {
            file_put_contents($file, json_encode([...$mismatch, 'test' => $test], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
        }
    }

    /** The OpenAPI path key for a route template: exact, else the same template with parameter names ignored. */
    private static function pathKey(string $uri, string $method): ?string
    {
        $cacheKey = $method.' '.$uri;

        if (array_key_exists($cacheKey, self::$paths)) {
            return self::$paths[$cacheKey];
        }

        $paths = self::spec()['paths'] ?? [];
        $blank = fn (string $p): string => (string) preg_replace('/\{[^}]+\}/', '{}', $p);
        $found = null;

        foreach ([$uri, null] as $exact) {
            foreach ($paths as $key => $item) {
                if (is_array($item) && isset($item[$method]) && ($exact !== null ? $key === $exact : $blank((string) $key) === $blank($uri))) {
                    $found = (string) $key;
                    break 2;
                }
            }
        }

        return self::$paths[$cacheKey] = $found;
    }

    /** @return array<string, mixed> */
    private static function spec(): array
    {
        if (self::$spec === null) {
            $file = getenv('OPENAPI_CONTRACT_SPEC');
            $file = is_string($file) && $file !== '' ? $file : dirname(__DIR__, 2).'/docs/openapi.json';
            $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            self::$spec = is_array($decoded) ? $decoded : [];
        }

        return self::$spec;
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator;
            $validator->setMaxErrors(10);
            $validator->parser()->setOption('defaultDraft', '2020-12');
            $validator->parser()->setOption('allowKeywordsAlongsideRef', true);
            $file = getenv('OPENAPI_CONTRACT_SPEC');
            $file = is_string($file) && $file !== '' ? $file : dirname(__DIR__, 2).'/docs/openapi.json';
            $validator->resolver()?->registerRaw((string) file_get_contents($file), self::BASE_URI);
            self::$validator = $validator;
        }

        return self::$validator;
    }

    private static function at(string $pointer): mixed
    {
        $node = self::spec();

        foreach (explode('/', ltrim($pointer, '/')) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);

            if (! is_array($node) || ! array_key_exists($part, $node)) {
                return null;
            }

            $node = $node[$part];
        }

        return $node;
    }

    private static function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    private static function leaf(ValidationError $error): ValidationError
    {
        while ($error->subErrors() !== []) {
            $error = $error->subErrors()[0];
        }

        return $error;
    }

    private static function describe(ValidationError $error): string
    {
        $deepest = $error;

        // In an anyOf / oneOf (multi-view resources), the branches whose discriminator (a `const`) failed are noise:
        // follow the branch that failed for a real reason.
        while ($deepest->subErrors() !== []) {
            $branches = $deepest->subErrors();
            $real = array_values(array_filter($branches, fn (ValidationError $b): bool => self::leaf($b)->keyword() !== 'const'));
            $deepest = $real[0] ?? $branches[0];
        }

        $at = '/'.implode('/', array_map('strval', $deepest->data()->fullPath()));
        $message = (new ErrorFormatter)->formatErrorMessage($deepest);

        return mb_substr("{$at}: {$deepest->keyword()}: {$message}", 0, 300);
    }
}
