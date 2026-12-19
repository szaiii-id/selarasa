<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Business rule violations of the costed stock movement flow (422).
 */
class StockMovementRuleException extends UnprocessableEntityHttpException implements DomainException
{
    public static function zeroQuantity(): self
    {
        return new self(
            'Quantity is too small: it rounds to 0.0000 in the base unit. Use at least 0.0001.'
        );
    }

    public static function negativeNetCost(): self
    {
        return new self(
            'The net cost cannot be negative: discount exceeds the gross cost plus allocated extra cost.'
        );
    }

    public static function purchaseRequiresCost(): self
    {
        return new self(
            'A PURCHASE_IN needs a net cost greater than zero. Use BONUS_IN for free goods.'
        );
    }

    public static function costOnlyForInbound(): self
    {
        return new self(
            'Cost fields can only be recorded on inbound movements (IN, PURCHASE_IN, BONUS_IN).'
        );
    }

    public static function inputUnitRequiresBaseUnit(): self
    {
        return new self(
            'The material has no base unit, so an input unit cannot be converted. Set the base unit first.'
        );
    }

    public static function quantityOrInputQuantity(): self
    {
        return new self('Provide either quantity (base unit) or input_qty with an optional input_unit_id, not both.');
    }

    public static function invalidMovementType(string $type): self
    {
        return new self("Invalid movement type: '{$type}'.");
    }

    public static function anomalyRequiresAcknowledgement(?string $variancePercent): self
    {
        $variance = $variancePercent !== null ? " ({$variancePercent}% versus the current cost)" : '';

        return new self(
            'This purchase price deviates too far from the current cost'.$variance.'. '.
            'An admin or manager must set anomaly_acknowledged to true to record it.'
        );
    }

    public static function anomalyReasonTooShort(): self
    {
        return new self(
            'Acknowledging a price anomaly requires a reason of at least 10 characters.'
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
