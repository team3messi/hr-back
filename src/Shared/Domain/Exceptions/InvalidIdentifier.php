<?php

declare(strict_types=1);

namespace HR\Shared\Domain\Exceptions;

final class InvalidIdentifier extends DomainException
{
    public static function notAUuidV7(string $value): self
    {
        return new self(sprintf('"%s" is not a valid UUID v7.', $value));
    }
}
