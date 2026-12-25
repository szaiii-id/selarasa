<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Normalised outcome of a gateway refund call or status lookup.
 *
 * `processing` also represents an unknown outcome (timeout / 5xx); callers
 * must never send a blind refund retry on it.
 */
final readonly class RefundResult
{
    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_NOT_FOUND = 'not_found';

    public const STATUS_MANUAL_REFUND_REQUIRED = 'manual_refund_required';

    public const STATUS_FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $sanitizedRawResponse
     */
    public function __construct(
        public string $status,
        public ?string $providerRefundId = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public array $sanitizedRawResponse = [],
    ) {}
}
