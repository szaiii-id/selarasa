<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

/**
 * Blind-close payload. `expected_balance` is never sent by the client: the
 * server computes it after locking the shift.
 */
final readonly class CloseShiftData
{
    private const MONEY_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /**
     * @param  array<int|string, int>|null  $denominationBreakdown
     */
    public function __construct(
        public int $expectedVersion,
        public string $closingBalance,
        public string $pinCode,
        public ?array $denominationBreakdown = null,
        public ?string $closingNote = null,
        public ?string $idempotencyKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['expected_version', 'closing_balance', 'pin_code'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        $closing = trim((string) $data['closing_balance']);

        if (preg_match(self::MONEY_PATTERN, $closing) !== 1) {
            throw new InvalidArgumentException('The closing balance must be a non-negative amount with at most two decimals.');
        }

        return new self(
            expectedVersion: (int) $data['expected_version'],
            closingBalance: $closing,
            pinCode: (string) $data['pin_code'],
            denominationBreakdown: isset($data['denomination_breakdown']) && is_array($data['denomination_breakdown'])
                ? $data['denomination_breakdown']
                : null,
            closingNote: isset($data['closing_note']) ? trim((string) $data['closing_note']) : null,
            idempotencyKey: isset($data['idempotency_key']) ? (string) $data['idempotency_key'] : null,
        );
    }
}
