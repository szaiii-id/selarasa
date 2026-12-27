<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only an admin may upload a held outbox with admin_override.
 */
final class OfflineOverrideForbiddenException extends AuthorizationException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Only an admin may use admin_override to upload offline orders.');
    }

    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
