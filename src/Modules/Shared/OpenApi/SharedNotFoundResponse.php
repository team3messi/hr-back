<?php

declare(strict_types=1);

namespace Modules\Shared\OpenApi;

use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One 404 for the whole API (owner): a single `NotFoundHttpException` response component, referenced by every
 * operation whose path has a `{parameter}` (an unknown or hidden record is a 404 there: model binding, scoped
 * lookups, A.18 "404 not 403"). Scramble's second, identical component for ModelNotFoundException is merged into it,
 * and an inline 404 is replaced by the reference. No per-method `@throws NotFoundHttpException` needed.
 */
final class SharedNotFoundResponse
{
    private const string NOT_FOUND = '\\'.NotFoundHttpException::class;

    private const string MODEL_NOT_FOUND = '\\'.ModelNotFoundException::class;

    public function __invoke(OpenApi $document): void
    {
        $components = $document->components;
        $components->responses[self::NOT_FOUND] ??= self::response();

        foreach ($document->paths as $path) {
            $parameterized = str_contains($path->path, '{');

            foreach ($path->operations as $operation) {
                $responses = [];
                $hasNotFound = false;

                foreach ($operation->responses ?? [] as $response) {
                    if (self::isNotFound($response, $components)) {
                        if (! $hasNotFound) {
                            $responses[] = self::reference($components);
                            $hasNotFound = true;
                        }

                        continue;
                    }

                    $responses[] = $response;
                }

                if ($parameterized && ! $hasNotFound) {
                    $responses[] = self::reference($components);
                }

                $operation->responses = $responses;
            }
        }

        $components->removeResponse(self::MODEL_NOT_FOUND);
    }

    private static function isNotFound(mixed $response, Components $components): bool
    {
        if ($response instanceof Response) {
            return (string) $response->code === '404';
        }

        if (! $response instanceof Reference || $response->referenceType !== 'responses') {
            return false;
        }

        if (in_array($response->fullName, [self::NOT_FOUND, self::MODEL_NOT_FOUND], true)) {
            return true;
        }

        $target = $components->responses[$response->fullName] ?? null;

        return $target instanceof Response && (string) $target->code === '404';
    }

    private static function reference(Components $components): Reference
    {
        return new Reference('responses', self::NOT_FOUND, $components);
    }

    private static function response(): Response
    {
        $body = (new ObjectType)
            ->addProperty('message', (new StringType)->setDescription('Error overview.'))
            ->setRequired(['message']);

        return Response::make(404)
            ->setDescription('Not found')
            ->setContent('application/json', Schema::fromType($body));
    }
}
