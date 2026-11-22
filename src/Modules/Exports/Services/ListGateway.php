<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Modules\Identity\Models\User;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Calls a list route of this API as a given user, in-process: the route's own middleware (auth, account.usable),
 * Form Request, Action and Resource run exactly as for a browser request, so an export can never see more than the
 * list shows. Only that user is authenticated (no session, no elevated context); the request, the guard, the default
 * guard and the locale are restored afterwards (the job may run inside another request, or in a long-lived worker).
 */
final readonly class ListGateway
{
    public function __construct(private Application $app) {}

    /**
     * @param  array<string, mixed>  $query
     * @param  string|null  $locale  the language the list answers in (default: the current one)
     * @return array{status: int, body: array<mixed>}
     */
    public function get(User $user, string $path, array $query, ?string $locale = null): array
    {
        $auth = $this->app->make('auth');
        $guard = $auth->guard('sanctum');
        $previousUser = $guard->hasUser() ? $guard->user() : null;
        $previousDriver = $auth->getDefaultDriver();
        $previousRequest = $this->app->make('request');
        $previousLocale = $this->app->getLocale();

        $request = Request::create('/api/v1/'.ltrim($path, '/'), 'GET', $query, [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ACCEPT_LANGUAGE' => $locale ?? $previousLocale,
        ]);

        $guard->setUser($user);
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');

        try {
            $response = $this->app->make(Router::class)->dispatch($request);
            $status = $response->getStatusCode();
            $content = $response->getContent();
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
            $content = '';
        } finally {
            $this->app->instance('request', $previousRequest);
            Facade::clearResolvedInstance('request');
            $auth->forgetGuards();
            $auth->shouldUse($previousDriver);

            if ($previousUser !== null) {
                $auth->guard('sanctum')->setUser($previousUser);
            }

            $this->app->setLocale($previousLocale);
        }

        $body = is_string($content) && $content !== '' ? json_decode($content, true) : null;

        return ['status' => $status, 'body' => is_array($body) ? $body : []];
    }

    /**
     * The query parameters a list route accepts: the top-level keys of its own Form Request's rules (the request is
     * built for that route as $user, so rules that depend on the route or the user resolve as for a real call). A route
     * without a Form Request accepts none. Null when the route does not exist.
     *
     * @return list<string>|null
     */
    public function acceptedKeys(User $user, string $path): ?array
    {
        $request = Request::create('/api/v1/'.ltrim($path, '/'), 'GET');

        try {
            $route = $this->app->make(Router::class)->getRoutes()->match($request);
        } catch (HttpExceptionInterface) {
            return null;
        }

        $route->bind($request);
        $request->setRouteResolver(fn (): Route => $route);
        $request->setUserResolver(fn (): User => $user);
        $keys = [];

        foreach ($this->formRequests($route) as $class) {
            $form = $class::createFrom($request);
            $form->setContainer($this->app);
            $callback = [$form, 'rules'];
            $rules = is_callable($callback) ? $this->app->call($callback) : [];

            foreach (is_array($rules) ? array_keys($rules) : [] as $key) {
                if (is_string($key)) {
                    $keys[] = explode('.', $key)[0];
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return list<class-string<FormRequest>> */
    private function formRequests(Route $route): array
    {
        $controller = $route->getAction('uses');

        if (! is_string($controller) || ! str_contains($controller, '@')) {
            return [];
        }

        [$class, $method] = explode('@', $controller, 2);

        if (! method_exists($class, $method)) {
            return [];
        }

        $found = [];

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), FormRequest::class)) {
                $found[] = $type->getName();
            }
        }

        return $found;
    }
}
