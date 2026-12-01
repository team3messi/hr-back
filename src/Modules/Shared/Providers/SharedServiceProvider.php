<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Dedoc\Scramble\Scramble;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use Modules\Shared\Console\ProductionCheckCommand;
use Modules\Shared\OpenApi\ConditionalResourceFields;
use Modules\Shared\OpenApi\ModuleTags;
use Modules\Shared\OpenApi\SharedNotFoundResponse;
use Modules\Shared\OpenApi\UnionDiscriminators;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Shared\Services\Settings;
use Modules\Shared\Validation\DateSafeValidator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class SharedServiceProvider extends ModuleServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        Settings::class => Settings::class,
    ];

    public function boot(): void
    {
        parent::boot();

        // A float is never a date: the date comparison rules no longer crash on a huge JSON number (E2E sweep).
        Validator::resolver(fn ($translator, array $data, array $rules, array $messages, array $attributes): DateSafeValidator => new DateSafeValidator($translator, $data, $rules, $messages, $attributes));

        // BE-03 / V28: before:today / after:tomorrow … show the relative date in the request language (Laravel only
        // translates such a value per attribute). Other parameters keep Laravel's behaviour: a date stays as written,
        // a field reference shows that field's display name.
        foreach (['before', 'before_or_equal', 'after', 'after_or_equal', 'date_equals'] as $rule) {
            Validator::replacer($rule, function (string $message, string $attribute, string $rule, array $parameters, $validator): string {
                $date = (string) ($parameters[0] ?? '');
                $word = strtolower($date);
                $display = in_array($word, ['today', 'tomorrow', 'yesterday', 'now'], true)
                    ? (string) __('dates.'.$word)
                    : (strtotime($date) === false && $validator instanceof \Illuminate\Validation\Validator ? $validator->getDisplayableAttribute($date) : $date);

                return str_replace(':date', $display, $message);
            });
        }

        // BE-03: required_array_keys names the missing keys by their display names (contract.type → "Contract type").
        Validator::replacer('required_array_keys', function (string $message, string $attribute, string $rule, array $parameters, $validator): string {
            $names = array_map(
                fn (mixed $key): string => $validator instanceof \Illuminate\Validation\Validator ? $validator->getDisplayableAttribute($attribute.'.'.$key) : (string) $key,
                $parameters,
            );

            return str_replace(':values', implode(app()->getLocale() === 'ar' ? '، ' : ', ', $names), $message);
        });

        // BE-03 / V28: Laravel's DEFAULT 403 text ("This action is unauthorized.", a policy or form-request denial with
        // no message of its own) follows the request language on the API; custom denial messages stay untouched. When
        // the refusal is about the caller's own record (G-10 / H-04, OwnRecordGuard), it says so with code own_record.
        $this->app->make(ExceptionHandler::class)->renderable(function (AccessDeniedHttpException $e, Request $request): ?JsonResponse {
            $default = in_array($e->getMessage(), ['', 'This action is unauthorized.', (string) __('This action is unauthorized.')], true);

            if (! $default || ! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            return $request->attributes->get(OwnRecordGuard::DENIED) === true
                ? response()->json(['message' => __('http.own_record'), 'code' => 'own_record'], 403)
                : response()->json(['message' => __('http.forbidden')], 403);
        });

        // V28: Laravel's DEFAULT 401 ("Unauthenticated.") and throttle 429 ("Too Many Attempts.") follow the request
        // language on the API too; a 429 keeps its Retry-After / X-RateLimit headers, custom 429 messages stay untouched.
        $this->app->make(ExceptionHandler::class)->renderable(fn (AuthenticationException $e, Request $request): ?JsonResponse => $e->getMessage() === 'Unauthenticated.' && ($request->is('api/*') || $request->expectsJson())
            ? response()->json(['message' => __('http.unauthenticated')], 401)
            : null);
        $this->app->make(ExceptionHandler::class)->renderable(fn (ThrottleRequestsException $e, Request $request): ?JsonResponse => $e->getMessage() === 'Too Many Attempts.' && ($request->is('api/*') || $request->expectsJson())
            ? response()->json(['message' => __('http.too_many_attempts')], 429, $e->getHeaders())
            : null);

        // A1: one OpenAPI tag per operation, the module's name.
        Scramble::resolveTagsUsing(ModuleTags::for(...));
        // A1: collapse early-return unions, add the `view` discriminator to multi-view resources.
        Scramble::afterOpenApiGenerated(new UnionDiscriminators);
        // One shared 404 (owner): every operation with a {parameter} references it; ModelNotFoundException merges in.
        Scramble::afterOpenApiGenerated(new SharedNotFoundResponse);
        // A key a multi-view resource may omit (when() / MissingValue in one of its returns) is documented as optional.
        Scramble::registerExtension(ConditionalResourceFields::class);
        // A route that answers several methods (apiResource update = PUT and PATCH) is documented under each of them.
        Scramble::configure()->resolveOperationMethodsUsing(
            fn (Route $route): array => array_values(array_diff(array_map('strtolower', $route->methods()), ['head'])),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([ProductionCheckCommand::class]); // H-22: run by the deploy before switching traffic
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
