<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The Idempotency-Key was reused with a different request payload.
 */
class IdempotencyConflictException extends ConflictHttpException implements DomainException
{
    public static function keyReused(): self
    {
        return new self(
            'The Idempotency-Key was already used with a different request payload.'
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
