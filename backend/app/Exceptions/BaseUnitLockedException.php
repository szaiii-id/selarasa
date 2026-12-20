<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when the base unit of a material is changed after stock movements
 * already recorded balances in the old unit.
 */
class BaseUnitLockedException extends ConflictHttpException implements DomainException
{
    public static function hasMovements(): self
    {
        return new self(
            'The base unit cannot be changed: stock movements already exist for this material.'
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
