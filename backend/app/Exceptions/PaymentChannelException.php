<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PaymentChannelException extends \RuntimeException implements DomainException
{
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status = Response::HTTP_CONFLICT,
    ) {
        parent::__construct($message);
    }

    public static function channelDisabled(string $channel): self
    {
        return new self('channel_disabled', "Payment channel {$channel} is disabled.", Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function invalidChannel(string $message = 'The selected payment channel is invalid.'): self
    {
        return new self('invalid_channel', $message, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function linkNotActive(): self
    {
        return new self('link_not_active', 'The payment link is no longer active.');
    }

    public static function activeIntentExists(): self
    {
        return new self('active_intent_exists', 'An active payment intent already exists for this payment link.');
    }

    public static function stockStillBlocked(string $message): self
    {
        return new self('stock_deduction_still_blocked', $message);
    }

    public static function invalidGatewayUrl(): self
    {
        return new self('invalid_gateway_url', 'The gateway returned a URL outside the configured allowlist.', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function linkNotFound(): self
    {
        return new self('payment_link_not_found', 'The payment link does not exist.', Response::HTTP_NOT_FOUND);
    }

    public static function activeLinkExists(): self
    {
        return new self('active_payment_link_exists', 'This remote order already has an active payment link.');
    }

    public static function linkAlreadyPaid(): self
    {
        return new self('payment_link_already_paid', 'A paid payment link cannot be cancelled or reissued.');
    }

    public static function linkExpiredCannotCancel(): self
    {
        return new self('payment_link_expired', 'An expired payment link cannot be cancelled; reissue it instead.');
    }

    public static function linkNotReissuable(): self
    {
        return new self('payment_link_not_reissuable', 'Only an expired payment link can be reissued.');
    }

    public static function orderNotRemote(): self
    {
        return new self('order_not_remote', 'The order is not an awaiting remote payment order.');
    }

    public static function linkHasPendingReviewIntent(): self
    {
        return new self(
            'payment_link_has_pending_review_intent',
            'The payment link still has an e-wallet/card payment under FDS review and cannot be changed.',
        );
    }

    public static function linkHasCapturedIntent(): self
    {
        return new self(
            'payment_link_has_captured_intent',
            'The payment link order still has a captured or unsettled payment that must be reconciled first.',
        );
    }

    public static function pendingReviewLocked(): self
    {
        return new self(
            'payment_intent_pending_review',
            'The payment is pending FDS review and cannot be changed until the provider resolves it.',
        );
    }

    public static function providerUnavailable(): self
    {
        return new self('payment_provider_unavailable', 'The payment provider could not create the transaction. Please try again.', Response::HTTP_BAD_GATEWAY);
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function statusCode(): int
    {
        return $this->status;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ], $this->status);
    }
}
