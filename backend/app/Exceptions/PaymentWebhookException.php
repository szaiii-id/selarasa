<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Webhook rejection with a deliberately generic client-facing message
 * (PRD-SR-PAY-003 §6.1). Prevents leaking whether an order/refund exists.
 */
final class PaymentWebhookException extends RuntimeException implements DomainException
{
    public const CODE_INVALID_SIGNATURE = 'invalid_webhook_signature';

    public const CODE_PROFILE_MISMATCH = 'webhook_profile_mismatch';

    public const CODE_INVALID_PAYLOAD = 'invalid_webhook_payload';

    private function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $statusCode,
    ) {
        parent::__construct($message);
    }

    public static function invalidSignature(): self
    {
        return new self(
            self::CODE_INVALID_SIGNATURE,
            'Invalid webhook signature.',
            401,
        );
    }

    public static function profileMismatch(): self
    {
        return new self(
            self::CODE_PROFILE_MISMATCH,
            'Webhook profile mismatch.',
            403,
        );
    }

    public static function invalidPayload(): self
    {
        return new self(
            self::CODE_INVALID_PAYLOAD,
            'Invalid webhook payload.',
            400,
        );
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
