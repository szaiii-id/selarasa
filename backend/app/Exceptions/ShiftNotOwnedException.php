<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thrown when a cashier acts on a shift session that belongs to someone else.
 *
 * Extends AuthorizationException so existing HTTP semantics (403) are kept.
 */
class ShiftNotOwnedException extends AuthorizationException implements DomainException
{
    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
