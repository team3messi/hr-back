<?php

declare(strict_types=1);

namespace Modules\Employees\OpenApi;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use LogicException;
use Modules\Employees\Services\EmployeeOverview;

/**
 * W-2: GET employees/{employee}/overview answers, per part, exactly the `data` of that part's own endpoint. Its 200
 * schema is therefore built from those endpoints' documented `data` schemas (EmployeeOverview::PARTS), so it can never
 * drift from them. `profile` is always there; every other part is optional (absent when its endpoint refuses you).
 */
final class EmployeeOverviewOpenApi
{
    private const string OVERVIEW = 'employees/{employee}/overview';

    /** Scramble's configuration lives in the container (one per app), so this runs on every boot. */
    public static function register(): void
    {
        Scramble::afterOpenApiGenerated(new self);
    }

    public function __invoke(OpenApi $openApi): void
    {
        $overview = self::operation($openApi, self::OVERVIEW);

        if ($overview === null) {
            return;
        }

        $parts = new ObjectType;

        foreach (EmployeeOverview::PARTS as $part => $uri) {
            $path = str_replace('{id}', '{employee}', explode('?', $uri)[0]);
            $data = self::dataSchema(self::operation($openApi, $path), $path);
            $parts->addProperty($part, $data);
        }

        $parts->setRequired(['profile']);

        $body = (new ObjectType)->addProperty('data', $parts)->setRequired(['data']);
        $responses = [];

        foreach ($overview->responses ?? [] as $response) {
            if (! ($response instanceof Response && (string) $response->code === '200')) {
                $responses[] = $response;
            }
        }

        array_unshift($responses, Response::make(200)
            ->setDescription('The parts you may see, each the `data` of its own endpoint')
            ->setContent('application/json', Schema::fromType($body)));
        $overview->responses = $responses;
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

        throw new LogicException("W-2 overview: GET {$path} has no documented 200 `data` to reuse.");
    }
}
