<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Gateway configuration / refund validation failure with a stable code
 * (PRD-SR-PAY-003 §10.3).
 */
final class PaymentGatewayValidationException extends UnprocessableEntityHttpException implements DomainException
{
    public const CODE_GATEWAY_DISABLED = 'gateway_disabled';

    public const CODE_SANDBOX_FORBIDDEN = 'sandbox_forbidden_in_production';

    public const CODE_PARTIAL_REQUIRES_ORDER = 'partial_refund_requires_order';

    public const CODE_UNSETTLED_MUST_BE_FULL = 'unsettled_refund_must_be_full';

    public const CODE_FULL_REFUND_AMOUNT_MISMATCH = 'full_refund_amount_mismatch';

    public const CODE_MDR_RATE_OVERLAP = 'mdr_rate_overlap';

    private function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function gatewayDisabled(): self
    {
        return new self(
            self::CODE_GATEWAY_DISABLED,
            'Dynamic QRIS gateway is disabled for this outlet.',
            ['source_type' => ['Dynamic QRIS gateway is disabled for this outlet.']],
        );
    }

    public static function sandboxForbiddenInProduction(): self
    {
        return new self(
            self::CODE_SANDBOX_FORBIDDEN,
            'The sandbox payment provider cannot be used in production.',
            ['gateway_provider' => ['The sandbox payment provider cannot be used in production.']],
        );
    }

    public static function partialRefundRequiresOrder(): self
    {
        return new self(
            self::CODE_PARTIAL_REQUIRES_ORDER,
            'Partial refunds require a settled order.',
            ['refund_type' => ['Partial refunds require a settled order.']],
        );
    }

    public static function unsettledRefundMustBeFull(): self
    {
        return new self(
            self::CODE_UNSETTLED_MUST_BE_FULL,
            'A captured-unsettled payment can only be refunded for its full captured amount.',
            ['amount' => ['A captured-unsettled payment can only be refunded for its full captured amount.']],
        );
    }

    public static function fullRefundAmountMismatch(): self
    {
        return new self(
            self::CODE_FULL_REFUND_AMOUNT_MISMATCH,
            'A full refund must equal the remaining refundable amount.',
            ['amount' => ['A full refund must equal the remaining refundable amount.']],
        );
    }

    public static function mdrRateOverlap(): self
    {
        return new self(
            self::CODE_MDR_RATE_OVERLAP,
            'The MDR rate overlaps another rate with the same scope, provider, method, amount tier and effective period.',
            ['min_amount' => ['The MDR rate overlaps an existing effective rate tier.']],
        );
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'errors' => $this->errors,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
