<?php

declare(strict_types=1);

namespace Modules\Shared\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * For models with `name_ar` (required) and `name_en` (optional) columns.
 * Exposes a virtual `name` in the current locale, falling back to Arabic.
 *
 * @mixin Model
 */
trait HasTranslatedName
{
    /** @return Attribute<string, never> */
    protected function name(): Attribute
    {
        return Attribute::get(function (): string {
            $english = $this->getAttribute('name_en');

            if (app()->getLocale() === 'en' && is_string($english) && $english !== '') {
                return $english;
            }

            return (string) $this->getAttribute('name_ar');
        });
    }
}
