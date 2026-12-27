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

    public static function orderMovementRequiresVoid(): self
    {
        return new self(
            'Order stock movements are corrected by voiding the order, not by recording a manual reversal.'
        );
    }

    public static function transferMovementRequiresTransferWorkflow(string $type): self
    {
        return new self(
            "Transfer movements ('{$type}') are corrected through the stock transfer workflow (receive, cancel, or discrepancy resolution), not by a manual reversal."
        );
    }

    public static function goodsReceiptMovementRequiresGrWorkflow(string $type): self
    {
        return new self(
            "Purchasing movements ('{$type}') with a goods receipt reference are corrected through the goods receipt workflow, not by a manual reversal."
        );
    }

    public static function refundRestockRequiresRestockWorkflow(): self
    {
        return new self(
            'REFUND_RESTOCK movements are managed by the refund restock workflow and cannot be reversed manually.'
        );
    }

    public static function notAReversibleOrderSale(string $type): self
    {
        return new self(
            "Only a SALE_OUT movement can be reversed for an order; got '{$type}'."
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
