<?php

declare(strict_types=1);

namespace Modules\Shared\OpenApi;

use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Discriminator;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use SplObjectStorage;

/**
 * A1 (Phase 10 §6c): one document pass over the generated OpenAPI, so the frontend's generated client gets real types.
 *  1. An anyOf whose branches are identical apart from descriptions (an early-return artefact, e.g. `if (! $viewer)
 *     return [... all false ...]`) is collapsed into its first branch.
 *  2. A union of object branches that each declare `view` as one distinct string literal (the multi-view resources)
 *     gets `discriminator: {propertyName: "view"}`.
 *     A union of response wrappers that are all exactly {data: X} (a controller answering different resources) is
 *     hoisted into one {data: anyOf [X…]}, so the discriminator sits on the resources themselves.
 *  3. A response that declares a binary media type (#[Response(…, mediaType: 'application/pdf', type: 'string',
 *     format: 'binary')] on a file route) loses the `application/json` entry Scramble inferred next to it.
 * The OpenAPI lint test (tests/Feature/Shared/OpenApiSchemaTest.php) fails on any union left without one.
 */
final class UnionDiscriminators
{
    public const string PROPERTY = 'view';

    /** @var SplObjectStorage<object, null> */
    private SplObjectStorage $seen;

    private ?Components $components = null;

    public function __invoke(OpenApi $document): void
    {
        $this->seen = new SplObjectStorage;
        $this->components = $document->components;
        $this->visit($document);

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($operation->responses ?? [] as $response) {
                    if ($response instanceof Response) {
                        self::dropInferredJsonNextToBinary($response);
                    }
                }
            }
        }
    }

    private static function dropInferredJsonNextToBinary(Response $response): void
    {
        $binary = false;

        foreach ($response->content as $mediaType => $entry) {
            $schema = $entry instanceof MediaType ? $entry->schema : $entry;

            if ($mediaType !== 'application/json' && $schema instanceof Schema && $schema->type->format === 'binary') {
                $binary = true;
            }
        }

        if ($binary) {
            unset($response->content['application/json']);
        }
    }

    private function visit(mixed $node): mixed
    {
        if (is_array($node)) {
            foreach ($node as $key => $value) {
                $node[$key] = $this->visit($value);
            }

            return $node;
        }

        if (! is_object($node) || $node instanceof Reference || ! str_starts_with($node::class, 'Dedoc\\Scramble\\Support\\Generator\\') || $this->seen->contains($node)) {
            return $node;
        }

        $this->seen->attach($node);

        foreach (get_object_vars($node) as $name => $value) {
            if (is_array($value) || is_object($value)) {
                $node->{$name} = $this->visit($value);
            }
        }

        return $node instanceof AnyOf ? $this->simplify($node) : $node;
    }

    private function simplify(AnyOf $union): Type
    {
        $unique = [];

        foreach ($union->items as $item) {
            $unique[$this->shape($item)] ??= $item;
        }

        $items = array_values($unique);

        $wrapped = $this->hoistData($items);

        if ($wrapped instanceof ObjectType) {
            $wrapped->setDescription($union->description);
            $wrapped->nullable = $union->nullable;

            return $wrapped;
        }

        if (count($items) === 1) {
            $only = $items[0];
            $only->setDescription($only->description !== '' ? $only->description : $union->description);
            $only->nullable = $only->nullable || $union->nullable;

            return $only;
        }

        $union->setItems($items);

        if ($this->discriminated($items)) {
            $union->setDiscriminator(new Discriminator(self::PROPERTY));
        }

        return $union;
    }

    /**
     * {data: A} | {data: B} → {data: A | B} (simplified again), when every branch is exactly a `data` wrapper.
     *
     * @param  list<Type>  $items
     */
    private function hoistData(array $items): ?ObjectType
    {
        if (count($items) < 2) {
            return null;
        }

        $inner = [];

        foreach ($items as $item) {
            if (! $item instanceof ObjectType || array_keys($item->properties) !== ['data']) {
                return null;
            }

            $inner[] = $item->properties['data'];
        }

        $data = $this->simplify((new AnyOf)->setItems($inner));
        $wrapper = new ObjectType;
        $wrapper->addProperty('data', $data);
        $wrapper->setRequired(['data']);

        return $wrapper;
    }

    /** @param  list<Type>  $items */
    private function discriminated(array $items): bool
    {
        $values = [];

        foreach ($items as $item) {
            $item = $this->resolved($item);

            if (! $item instanceof ObjectType) {
                continue; // e.g. the null of a nullable union
            }

            $view = $item->properties[self::PROPERTY] ?? null;

            $literal = $view instanceof StringType ? ($view->enum === [] ? $view->const : (count($view->enum) === 1 ? $view->enum[0] : null)) : null;

            if (! is_string($literal)) {
                return false;
            }

            $values[] = $literal;
        }

        return count($values) >= 2 && count(array_unique($values)) === count($values);
    }

    /** A `$ref` branch is checked against the component schema it names. */
    private function resolved(Type $type): Type
    {
        if ($type instanceof Reference && $this->components instanceof Components && is_string($type->fullName) && $this->components->hasSchema($type->fullName)) {
            return $this->components->getSchema($type->fullName)->type;
        }

        return $type;
    }

    /** The serialized branch without descriptions: two branches with the same shape are the same type. */
    private function shape(Type $type): string
    {
        return (string) json_encode(self::withoutDescriptions($type->toArray()));
    }

    private static function withoutDescriptions(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        unset($value['description']);

        return array_map(self::withoutDescriptions(...), $value);
    }
}
