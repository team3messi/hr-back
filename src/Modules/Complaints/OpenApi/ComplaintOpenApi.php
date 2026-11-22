<?php

declare(strict_types=1);

namespace Modules\Complaints\OpenApi;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Discriminator;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;

/**
 * Phase 10 A1 (typed OpenAPI for hr-front's generated client): the complaint resources are one of several VIEWS
 * (handler / complainant / disclosed). Each view becomes a named schema whose `viewer_role` is a single value, and the
 * union gets `viewer_role` as its discriminator. The JSON bodies do not change (viewer_role is already in them).
 * The signed attachment file is a binary download.
 */
final class ComplaintOpenApi
{
    /** Scramble's configuration lives in the container (one per app), so this runs on every boot. */
    public static function register(): void
    {
        Scramble::afterOpenApiGenerated(new self);
    }

    public function __invoke(OpenApi $openApi): void
    {
        self::discriminate($openApi, 'ComplaintResource', 'Complaint', fn (ObjectType $view): string => match (true) {
            $view->hasProperty('channel') => 'handler',
            $view->hasProperty('level') => 'complainant',
            default => 'disclosed',
        });

        self::discriminate($openApi, 'ComplaintListItemResource', 'ComplaintListItem', fn (ObjectType $view): string => $view->hasProperty('channel') ? 'handler' : 'complainant');

        self::binary($openApi, 'complaints.attachments.file', 'application/octet-stream');
    }

    /**
     * @param  callable(ObjectType): string  $viewOf  the viewer_role value of one variant
     */
    public static function discriminate(OpenApi $openApi, string $schemaName, string $prefix, callable $viewOf): void
    {
        $key = self::schemaKey($openApi, $schemaName);
        $union = $key === null ? null : $openApi->components->schemas[$key]->type;

        if (! $union instanceof AnyOf) {
            return;
        }

        $references = [];
        $mapping = [];

        foreach ($union->items as $item) {
            if (! $item instanceof ObjectType) {
                return; // not the expected shape: leave the document untouched
            }

            $view = $viewOf($item);
            $item->addProperty('viewer_role', (new StringType)->enum([$view])
                ->setDescription('What this response contains (the discriminator of '.$schemaName.').'));
            $name = $prefix.ucfirst($view).'View';
            $references[] = $openApi->components->addSchema($name, Schema::fromType($item)->setTitle($name));
            $mapping[$view] = '#/components/schemas/'.$name;
        }

        $union->setItems($references);
        $union->setDiscriminator(new Discriminator('viewer_role', $mapping));
    }

    /** Documents the 200 response of an operation as a file download. */
    public static function binary(OpenApi $openApi, string $operationId, string $mediaType): void
    {
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                if ($operation->operationId !== $operationId) {
                    continue;
                }

                foreach ($operation->responses ?? [] as $response) {
                    if ($response instanceof Response && in_array($response->code, [200, '200'], true)) {
                        $response->content = [];
                        $response->setContent($mediaType, Schema::fromType((new StringType)->format('binary')));
                        $response->setDescription('The file.');
                    }
                }
            }
        }
    }

    private static function schemaKey(OpenApi $openApi, string $name): ?string
    {
        foreach (array_keys($openApi->components->schemas) as $key) {
            if ($key === $name || str_ends_with($key, '\\'.$name)) {
                return $key;
            }
        }

        return null;
    }
}
