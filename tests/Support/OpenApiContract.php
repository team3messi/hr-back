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
 * On by default (CONTRIBUTING.md, "OpenAPI contract check"):
 *  - default (or OPENAPI_CONTRACT=fail): a mismatch fails the test;
 *  - OPENAPI_CONTRACT=report: each mismatch is appended as one JSON line to OPENAPI_CONTRACT_REPORT (a file path);
 *  - OPENAPI_CONTRACT=off: no check.
 * OPENAPI_CONTRACT_SPEC overrides the document; by default it is generated fresh from the current code (specFile()). Server errors (5xx) are skipped: they are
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

    /** 'fail' by default; OPENAPI_CONTRACT=report only reports; OPENAPI_CONTRACT=off disables the check (null). */
    public static function mode(): ?string
    {
        $mode = getenv('OPENAPI_CONTRACT');

        return match ($mode) {
            'off' => null,
            'report' => 'report',
            default => 'fail',
        };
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

        // Test-only probe routes are not part of the API; no real api/v1 route is a closure (NoClosureApiRoutesTest).
        if ($route->getActionName() === 'Closure') {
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
            $decoded = json_decode((string) file_get_contents(self::specFile()), true, 512, JSON_THROW_ON_ERROR);
            self::$spec = is_array($decoded) ? $decoded : [];
        }

        return self::$spec;
    }

    /**
     * The document to check against: OPENAPI_CONTRACT_SPEC when set; otherwise one generated FRESH from the current
     * code, never the committed docs/openapi.json (it lags the code until regenerated) and never Scramble's cache
     * (scramble:export uses the uncached generator). Generated once per code state (a fingerprint of the files that
     * shape the document) in a separate process, and shared by the parallel test processes under a file lock.
     */
    private static function specFile(): string
    {
        static $file = null;

        if (is_string($file)) {
            return $file;
        }

        $override = getenv('OPENAPI_CONTRACT_SPEC');

        if (is_string($override) && $override !== '') {
            return $file = $override;
        }

        $root = dirname(__DIR__, 2);
        $dir = $root.'/storage/framework/testing/openapi-contract';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $target = $dir.'/'.self::fingerprint($root).'.json';
        $lock = fopen($dir.'/generate.lock', 'c');
        if ($lock === false) {
            throw new AssertionFailedError('OpenAPI contract: cannot open the generation lock in '.$dir);
        }

        flock($lock, LOCK_EX);

        try {
            if (! is_file($target)) {
                self::generate($root, $target);

                foreach (glob($dir.'/*.json') ?: [] as $old) { // documents of earlier code states
                    if ($old !== $target) {
                        @unlink($old);
                    }
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $file = $target;
    }

    /** Path + mtime + size of every file that shapes the document. */
    private static function fingerprint(string $root): string
    {
        $parts = [];
        foreach (['src', 'routes', 'app', 'lang'] as $folder) {
            if (! is_dir($root.'/'.$folder)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $info) {
                if ($info instanceof \SplFileInfo && $info->isFile()) {
                    $parts[] = $info->getPathname().':'.$info->getMTime().':'.$info->getSize();
                }
            }
        }

        foreach (['config/scramble.php', 'bootstrap/app.php', 'composer.lock'] as $one) {
            $parts[] = $one.':'.(is_file($root.'/'.$one) ? filemtime($root.'/'.$one).':'.filesize($root.'/'.$one) : '-');
        }

        sort($parts);

        return sha1(implode("\n", $parts));
    }

    /** scramble:export into $target (atomically), against this process's own test database. */
    private static function generate(string $root, string $target): void
    {
        $partial = $target.'.'.getmypid().'.tmp';
        $env = [
            ...getenv(),
            'APP_ENV' => 'testing',
            'DB_DATABASE' => (string) config('database.connections.'.config('database.default').'.database'),
        ];
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=2G', $root.'/artisan', 'scramble:export', '--path='.$partial],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );

        if (! is_resource($process)) {
            throw new AssertionFailedError('OpenAPI contract: could not start scramble:export');
        }

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0 || ! is_file($partial)) {
            @unlink($partial);

            throw new AssertionFailedError('OpenAPI contract: scramble:export failed: '.mb_substr((string) $output, 0, 2000));
        }

        rename($partial, $target);
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator;
            $validator->setMaxErrors(10);
            $validator->parser()->setOption('defaultDraft', '2020-12');
            $validator->parser()->setOption('allowKeywordsAlongsideRef', true);
            $validator->resolver()?->registerRaw((string) file_get_contents(self::specFile()), self::BASE_URI);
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
