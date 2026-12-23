<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

/**
 * Two-stage force close: a closing balance reconciles immediately, a null
 * closing balance only cuts the session (`pending_count`).
 */
final readonly class ForceCloseShiftData
{
    private const MONEY_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /**
     * @param  array<int|string, int>|null  $denominationBreakdown
     */
    public function __construct(
        public int $expectedVersion,
        public ?string $closingBalance,
        public string $notes,
        public ?array $denominationBreakdown = null,
        public ?string $idempotencyKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['expected_version', 'notes'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        $closing = array_key_exists('closing_balance', $data) && $data['closing_balance'] !== null
            ? trim((string) $data['closing_balance'])
            : null;

        if ($closing !== null && preg_match(self::MONEY_PATTERN, $closing) !== 1) {
            throw new InvalidArgumentException('The closing balance must be a non-negative amount with at most two decimals.');
        }

        return new self(
            expectedVersion: (int) $data['expected_version'],
            closingBalance: $closing,
            notes: trim((string) $data['notes']),
            denominationBreakdown: isset($data['denomination_breakdown']) && is_array($data['denomination_breakdown'])
                ? $data['denomination_breakdown']
                : null,
            idempotencyKey: isset($data['idempotency_key']) ? (string) $data['idempotency_key'] : null,
        );
    }
}
