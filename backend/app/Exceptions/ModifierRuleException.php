<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Thrown when a combination of modifier options cannot be applied to a
 * recipe: conflicting REPLACE rules on the same target, or a resulting
 * quantity that rounds away at storage precision.
 */
class ModifierRuleException extends UnprocessableEntityHttpException implements DomainException
{
    /**
     * @param  list<array{id: int, name: string}>  $options
     */
    public static function duplicateReplace(int $targetRawMaterialId, array $options): self
    {
        $labels = array_map(
            static fn (array $option): string => sprintf('%s (#%d)', $option['name'], $option['id']),
            $options
        );

        return new self(
            "Two or more selected modifier options replace the same raw material #{$targetRawMaterialId}: ".
            implode(', ', $labels).'.'
        );
    }

    public static function zeroQuantity(int $rawMaterialId): self
    {
        return new self(
            "The resolved quantity for raw material #{$rawMaterialId} rounds to 0.0000; ".
            'use a larger quantity or smaller scale.'
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
