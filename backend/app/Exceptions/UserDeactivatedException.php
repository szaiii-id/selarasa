<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Thrown when a deactivated account tries to authenticate or verify its PIN.
 *
 * Extends AccessDeniedHttpException so existing HTTP semantics (403) and the
 * verify-pin controller's catch block keep working.
 */
class UserDeactivatedException extends AccessDeniedHttpException implements DomainException
{
    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
