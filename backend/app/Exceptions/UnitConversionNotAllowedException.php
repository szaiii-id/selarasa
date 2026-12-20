<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Thrown when a unit conversion is physically meaningless or would corrupt
 * the conversion graph (cross-dimension without context, missing path, cycle).
 */
class UnitConversionNotAllowedException extends UnprocessableEntityHttpException implements DomainException
{
    public static function incompatibleDimensions(
        string $fromCode,
        string $toCode,
        string $fromDimension,
        string $toDimension
    ): self {
        return new self(
            "Cannot convert {$fromCode} ({$fromDimension}) to {$toCode} ({$toDimension}): ".
            'the unit dimensions are incompatible.'
        );
    }

    public static function packagingRequiresIngredient(string $fromCode, string $toCode): self
    {
        return new self(
            "Converting {$fromCode} to {$toCode} across the packaging dimension requires ".
            'an ingredient-specific rule.'
        );
    }

    public static function noPath(string $fromCode, string $toCode, ?int $ingredientId): self
    {
        $scope = $ingredientId === null ? 'global' : "ingredient #{$ingredientId}";

        return new self(
            "No conversion path from {$fromCode} to {$toCode} in the {$scope} conversion graph."
        );
    }

    public static function cycle(string $fromCode, string $toCode, ?int $ingredientId): self
    {
        $scope = $ingredientId === null ? 'global' : "ingredient #{$ingredientId}";

        return new self(
            "Adding {$fromCode} -> {$toCode} would create a cycle in the {$scope} conversion graph."
        );
    }

    public static function selfConversion(): self
    {
        return new self('A unit cannot be converted to itself.');
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
