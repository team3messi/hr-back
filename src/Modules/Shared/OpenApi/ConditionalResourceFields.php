<?php

declare(strict_types=1);

namespace Modules\Shared\OpenApi;

use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Reference\MethodCallReferenceType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\JsonResourceTypeToSchema;

/**
 * Documentation only (never changes what the API returns). A resource whose toArray() has several returns (multi-view
 * resources: one array per view) reaches Scramble as a UNION of arrays, which Scramble transforms as is: its
 * conditional-field handling (when() / mergeWhen() / MissingValue → an optional key) only runs for a single array, so
 * a key a view may omit was documented as required. Here each array of the union goes through the same handling
 * first, so in every view a conditionally omitted key is optional. Anything else is left to Scramble.
 */
final class ConditionalResourceFields extends JsonResourceTypeToSchema
{
    /**
     * @param  ObjectType  $type
     * @return OpenApiType|Reference|null
     */
    public function toSchema(Type $type)
    {
        $generic = $type instanceof Generic ? $type : new Generic($type->name, [new UnknownType]);
        $array = ReferenceTypeResolver::getInstance()->resolve(new GlobalScope, new MethodCallReferenceType($generic, 'toArray', arguments: []));

        if (! $array instanceof Union || array_filter($array->types, fn (Type $t): bool => ! $t instanceof KeyedArrayType) !== []) {
            return parent::toSchema($type);
        }

        foreach ($array->types as $branch) {
            /** @var KeyedArrayType $branch */
            $branch->items = $this->flattenMergeValues($branch->items);
            $branch->isList = KeyedArrayType::checkIsList($branch->items);
        }

        return $this->openApiTransformer->getOrCreateSchemaReference(
            $this->defaultReference($type),
            fn () => $this->openApiTransformer->transform($array),
        );
    }
}
