<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

/**
 * Handover payload: the outgoing cashier counts the drawer physically
 * (`amount_counted`) without seeing the expected amount.
 */
final readonly class HandoverShiftData
{
    private const MONEY_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /**
     * @param  array<int|string, int>|null  $denominationBreakdown
     */
    public function __construct(
        public string $toUserId,
        public string $toUserPin,
        public string $pinCode,
        public string $amountCounted,
        public ?array $denominationBreakdown = null,
        public ?string $notes = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['to_user_id', 'to_user_pin', 'pin_code', 'amount_counted'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        $counted = trim((string) $data['amount_counted']);

        if (preg_match(self::MONEY_PATTERN, $counted) !== 1) {
            throw new InvalidArgumentException('The counted amount must be a non-negative amount with at most two decimals.');
        }

        return new self(
            toUserId: (string) $data['to_user_id'],
            toUserPin: (string) $data['to_user_pin'],
            pinCode: (string) $data['pin_code'],
            amountCounted: $counted,
            denominationBreakdown: isset($data['denomination_breakdown']) && is_array($data['denomination_breakdown'])
                ? $data['denomination_breakdown']
                : null,
            notes: isset($data['notes']) ? trim((string) $data['notes']) : null,
        );
    }
}
