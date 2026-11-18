<?php

declare(strict_types=1);

namespace HR\Shared\Domain\Exceptions;

use DomainException as PhpDomainException;

/**
 * Base class for every business-rule violation raised by the Domain or Application layers.
 *
 * The HTTP layer maps subclasses to JSON error responses; the Domain never knows about HTTP.
 */
abstract class DomainException extends PhpDomainException {}
