<?php

declare(strict_types=1);

namespace HR\Shared\Domain\Identity;

use HR\Shared\Domain\Exceptions\InvalidIdentifier;
use Stringable;

/**
 * Base value object for entity identifiers (UUID v7, RFC 9562).
 *
 * IDs are generated in the domain, so an entity has its identity before it is persisted.
 * UUID v7 is time-ordered, which keeps PostgreSQL B-tree indexes compact as data grows.
 *
 * Each entity declares its own subclass (e.g. `final class EmployeeId extends Identifier {}`),
 * so an EmployeeId can never be passed where a DepartmentId is expected.
 */
abstract class Identifier implements Stringable
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    final private function __construct(private readonly string $value) {}

    final public static function generate(): static
    {
        // 48-bit Unix timestamp in milliseconds, then 74 random bits.
        $timestampMs = (int) floor(microtime(true) * 1000);
        $bytes = pack('J', $timestampMs);
        $bytes = substr($bytes, 2).random_bytes(10);

        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70); // version 7
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // RFC 9562 variant

        $hex = bin2hex($bytes);

        return new static(sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        ));
    }

    final public static function fromString(string $value): static
    {
        $normalized = strtolower($value);

        if (preg_match(self::PATTERN, $normalized) !== 1) {
            throw InvalidIdentifier::notAUuidV7($value);
        }

        return new static($normalized);
    }

    final public function toString(): string
    {
        return $this->value;
    }

    final public function equals(self $other): bool
    {
        return $other instanceof static && $this->value === $other->value;
    }

    final public function __toString(): string
    {
        return $this->value;
    }
}
