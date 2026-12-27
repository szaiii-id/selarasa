<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

final readonly class WebhookSignatureResult
{
    public const SLOT_CURRENT = 'current';

    public const SLOT_PREVIOUS = 'previous';

    public const SLOT_SERVER_KEY_FALLBACK = 'server_key_fallback';

    public function __construct(
        public bool $matched,
        public ?string $slot = null,
        public ?string $reason = null,
    ) {}
}
