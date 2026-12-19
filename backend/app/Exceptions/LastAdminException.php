<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thrown when an action would remove the last remaining active administrator.
 *
 * Extends AuthorizationException so existing HTTP semantics (403) are kept.
 */
class LastAdminException extends AuthorizationException implements DomainException
{
    public static function cannotDeactivate(): self
    {
        return new self('Cannot deactivate the last remaining active administrator.');
    }

    public static function cannotDelete(): self
    {
        return new self('Cannot delete the last remaining active administrator.');
    }

    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
