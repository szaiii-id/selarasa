<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The movement was already reversed; a movement can be corrected only once.
 */
class ReversalConflictException extends ConflictHttpException implements DomainException
{
    public static function alreadyReversed(int $movementId): self
    {
        return new self("Stock movement {$movementId} was already reversed.");
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
