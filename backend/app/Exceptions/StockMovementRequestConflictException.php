<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A movement request was already reviewed (approved or rejected).
 */
class StockMovementRequestConflictException extends ConflictHttpException implements DomainException
{
    public static function alreadyReviewed(string $status): self
    {
        return new self("This stock movement request was already reviewed (status: {$status}).");
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
