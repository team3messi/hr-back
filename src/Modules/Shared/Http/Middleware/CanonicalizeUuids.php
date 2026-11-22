<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security audit G-47: every UUID that enters the API (route parameters, query string, request body) is lower-cased ONCE,
 * here, before route-model binding, authorization and validation. PostgreSQL and the `uuid` / `exists` rules accept an
 * upper-case UUID, so without this an upper-cased own id could slip past a string comparison in a self / party check.
 * Only values (and array keys) that are entirely a UUID are touched; free text is never changed.
 */
final class CanonicalizeUuids
{
    private const string UUID = '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/';

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if ($route instanceof Route) {
            foreach ($route->parameters() as $name => $value) {
                if (is_string($value) && preg_match(self::UUID, $value) === 1) {
                    $route->setParameter($name, strtolower($value));
                }
            }
        }

        $request->query->replace($this->canonicalize($request->query->all()));
        $request->request->replace($this->canonicalize($request->request->all()));

        if ($request->isJson()) {
            $request->json()->replace($this->canonicalize($request->json()->all()));
        }

        return $next($request);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function canonicalize(array $values): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            // Info §8.3 #7: a UUID used as an array key ({"scores": {"<UUID>": 3}}) is lower-cased like a value.
            if (is_string($key) && preg_match(self::UUID, $key) === 1) {
                $key = strtolower($key);
            }

            if (is_array($value)) {
                $value = $this->canonicalize($value);
            } elseif (is_string($value) && preg_match(self::UUID, $value) === 1) {
                $value = strtolower($value);
            }

            $result[$key] = $value;
        }

        return $result;
    }
}
