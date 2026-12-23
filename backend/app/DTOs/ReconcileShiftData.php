<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

/**
 * Physical count for a shift already cut by a force close (`pending_count`).
 */
final readonly class ReconcileShiftData
{
    private const MONEY_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /**
     * @param  array<int|string, int>|null  $denominationBreakdown
     */
    public function __construct(
        public int $expectedVersion,
        public string $closingBalance,
        public ?array $denominationBreakdown = null,
        public ?string $notes = null,
        public ?string $idempotencyKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['expected_version', 'closing_balance'] as $field) {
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
            denominationBreakdown: isset($data['denomination_breakdown']) && is_array($data['denomination_breakdown'])
                ? $data['denomination_breakdown']
                : null,
            notes: isset($data['notes']) ? trim((string) $data['notes']) : null,
            idempotencyKey: isset($data['idempotency_key']) ? (string) $data['idempotency_key'] : null,
        );
    }
}
