<?php

declare(strict_types=1);

namespace Modules\Dashboard\OpenApi;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use LogicException;
use Modules\Dashboard\Services\MyHome;

/**
 * V45: GET me/home answers, per part, exactly the `data` of that part's own endpoint, so its 200 schema is built from
 * those endpoints' documented `data` (MyHome::PARTS) and can never drift from them. Every part is optional (absent
 * when its endpoint refuses you); `meta.totals` has an integer per list part.
 */
final class MyHomeOpenApi
{
    private const string HOME = 'me/home';

    public static function register(): void
    {
        Scramble::afterOpenApiGenerated(new self);
    }

    public function __invoke(OpenApi $openApi): void
    {
        $home = self::operation($openApi, self::HOME);

        if ($home === null) {
            return;
        }

        $parts = new ObjectType;
        $totals = new ObjectType;

        foreach (MyHome::PARTS as $part => $uri) {
            $path = preg_replace('/\{(?!id\})[a-z]+\}/', '', explode('?', $uri)[0]) ?? '';
            $path = str_replace('{id}', '{employee}', $path);
            $parts->addProperty($part, self::dataSchema(self::operation($openApi, $path), $path));

            if (str_contains($uri, 'per_page=') || in_array($part, ['custody', 'contracts'], true)) {
                $totals->addProperty($part, new IntegerType);
            }
        }

        $meta = (new ObjectType)->addProperty('totals', $totals)->setRequired(['totals']);
        $body = (new ObjectType)->addProperty('data', $parts)->addProperty('meta', $meta)->setRequired(['data', 'meta']);
        $responses = [];

        foreach ($home->responses ?? [] as $response) {
            if (! ($response instanceof Response && (string) $response->code === '200')) {
                $responses[] = $response;
            }
        }

        array_unshift($responses, Response::make(200)
            ->setDescription('The parts you may see, each the `data` of its own endpoint, and each list\'s full count')
            ->setContent('application/json', Schema::fromType($body)));
        $home->responses = $responses;
    }

    private static function operation(OpenApi $openApi, string $path): ?Operation
    {
        foreach ($openApi->paths as $candidate) {
            if (trim($candidate->path, '/') === $path) {
                return $candidate->operations['get'] ?? null;
            }
        }

        return null;
    }

    /** The documented `data` of an endpoint's 200 answer (fails the generation loudly when it is missing). */
    private static function dataSchema(?Operation $operation, string $path): Type
    {
        foreach ($operation->responses ?? [] as $response) {
            if (! ($response instanceof Response && (string) $response->code === '200')) {
                continue;
            }

            $entry = $response->content['application/json'] ?? null;
            $schema = $entry instanceof MediaType ? $entry->schema : $entry;

            if ($schema instanceof Schema && $schema->type instanceof ObjectType && $schema->type->hasProperty('data')) {
                return $schema->type->getProperty('data');
            }
        }

        throw new LogicException("V45 me/home: GET {$path} has no documented 200 `data` to reuse.");
    }
}
