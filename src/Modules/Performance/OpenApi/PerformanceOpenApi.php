<?php

declare(strict_types=1);

namespace Modules\Performance\OpenApi;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;

/**
 * Phase 10 A1: EvaluationResource is ONE shape: the list row is the detail view without the detail-only fields. Scramble
 * sees two branches (list / detail); they become one object whose detail-only fields are documented as optional
 * (present on GET evaluations/{id} and the action responses). The JSON bodies do not change.
 */
final class PerformanceOpenApi
{
    /** Scramble's configuration lives in the container (one per app), so this runs on every boot. */
    public static function register(): void
    {
        Scramble::afterOpenApiGenerated(new self);
    }

    public function __invoke(OpenApi $openApi): void
    {
        foreach ($openApi->components->schemas as $key => $schema) {
            if ($key !== 'EvaluationResource' && ! str_ends_with($key, '\\EvaluationResource')) {
                continue;
            }

            $union = $schema->type;

            if (! $union instanceof AnyOf) {
                return;
            }

            $merged = new ObjectType;
            $required = null;

            foreach ($union->items as $item) {
                if (! $item instanceof ObjectType) {
                    return; // not the expected shape: leave the document untouched
                }

                foreach ($item->properties as $name => $property) {
                    if (! $merged->hasProperty($name)) {
                        $merged->addProperty($name, $property);
                    }
                }

                $required = $required === null ? $item->required : array_values(array_intersect($required, $item->required));
            }

            $merged->setRequired($required ?? []);
            $merged->setDescription('An evaluation. The list rows carry the fields marked required; GET evaluations/{id} and the action responses add the detail fields (scores, attendance, comments, history).');
            $schema->type = $merged;
        }
    }
}
