<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a unit cannot be removed or reshaped because masters or
 * history still reference it. Deactivating is the supported alternative.
 */
class UnitInUseException extends ConflictHttpException implements DomainException
{
    public static function cannotDelete(string $code): self
    {
        return new self(
            "Unit {$code} is still used by materials or conversions. Deactivate it instead."
        );
    }

    public static function cannotChangeDimension(string $code): self
    {
        return new self(
            "Unit {$code} is still used by materials or conversions; its dimension cannot change."
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
