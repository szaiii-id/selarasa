<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Payment intent lifecycle / blocker / void guard conflicts
 * (PRD-SR-PAY-003 §10.3).
 */
final class PaymentIntentConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_PENDING = 'payment_intent_pending';

    public const CODE_UNSETTLED = 'payment_unsettled_exists';

    public const CODE_SHIFT_PENDING = 'pending_payment_intents';

    public const CODE_GATEWAY_REFUND_REQUIRED = 'gateway_refund_required';

    public const CODE_INVALID_STATE = 'invalid_intent_state';

    public const CODE_SHIFT_PARTIALLY_PAID = 'shift_has_partially_paid_orders';

    public const CODE_ACTIVE_QRIS = 'active_qris_intent_exists';

    public const CODE_ORDER_PARTIALLY_PAID = 'order_partially_paid';

    public const CODE_PENDING_REVIEW = 'payment_intent_pending_review';

    /**
     * @param  array<string, mixed>  $context
     */
    private function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public static function pendingIntentExists(): self
    {
        return new self(
            self::CODE_PENDING,
            'A QRIS payment intent is still pending for this bill or shift. Wait for it, or cancel/expire it first.',
        );
    }

    public static function unsettledIntentExists(): self
    {
        return new self(
            self::CODE_UNSETTLED,
            'A captured gateway payment still needs settlement or resolution in the Back Office.',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $paymentIntents
     */
    public static function pendingForShift(array $paymentIntents = []): self
    {
        return new self(
            self::CODE_SHIFT_PENDING,
            'The shift still has pending payment intents. Complete, expire, or cancel them before closing the shift.',
            ['payment_intents' => $paymentIntents],
        );
    }

    public static function gatewayRefundRequired(): self
    {
        return new self(
            self::CODE_GATEWAY_REFUND_REQUIRED,
            'Gateway-captured orders cannot be voided. Issue a refund from the Back Office instead.',
        );
    }

    public static function invalidIntentState(): self
    {
        return new self(
            self::CODE_INVALID_STATE,
            'The payment intent is not in a state that allows this action.',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     */
    public static function partiallyPaidForShift(array $orders = []): self
    {
        return new self(
            self::CODE_SHIFT_PARTIALLY_PAID,
            'The shift still has partially paid orders. Complete or cancel them before closing the shift.',
            ['partially_paid_orders' => $orders],
        );
    }

    public static function activeQrisExists(): self
    {
        return new self(
            self::CODE_ACTIVE_QRIS,
            'This order already has an active QRIS payment intent. Retry after it expires or cancel it first.',
        );
    }

    public static function orderPartiallyPaid(): self
    {
        return new self(
            self::CODE_ORDER_PARTIALLY_PAID,
            'The order is partially paid and locked until the payment session is completed or cancelled.',
        );
    }

    public static function orderNotPayable(): self
    {
        return new self(
            self::CODE_INVALID_STATE,
            'The order is not awaiting payment.',
        );
    }

    public static function pendingReviewLocked(): self
    {
        return new self(
            self::CODE_PENDING_REVIEW,
            'The card payment is pending FDS review and cannot be changed until the provider resolves it.',
        );
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            ...$this->context,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
