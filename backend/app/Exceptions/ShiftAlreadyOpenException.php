<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a cashier tries to open a second shift session.
 *
 * Extends ConflictHttpException so existing HTTP semantics (409) are kept.
 */
class ShiftAlreadyOpenException extends ConflictHttpException implements DomainException
{
    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
