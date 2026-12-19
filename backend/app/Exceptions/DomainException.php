<?php

declare(strict_types=1);

namespace App\Exceptions;

use Throwable;

/**
 * Marker for exceptions that describe a business rule violation and know
 * which HTTP status they should be rendered with.
 */
interface DomainException extends Throwable
{
    public function statusCode(): int;
}
