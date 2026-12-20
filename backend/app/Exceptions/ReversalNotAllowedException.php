<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A reversal that is impossible without corrupting the ledger or balance.
 */
class ReversalNotAllowedException extends UnprocessableEntityHttpException implements DomainException
{
    public static function cannotReverseReversal(): self
    {
        return new self(
            'A reversal cannot be reversed. Record a new movement instead.'
        );
    }

    public static function wouldMakeStockNegative(string $material, string $available, string $delta): self
    {
        return new self(
            "Reversing would make stock of '{$material}' negative: ".
            "available {$available}, reversal delta {$delta}."
        );
    }

    public static function wouldMakeValueNegative(string $material, string $value, string $delta): self
    {
        return new self(
            "Reversing would make the inventory value of '{$material}' negative: ".
            "current value {$value}, reversal delta {$delta}."
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
