<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Models\CashierShiftCashMovement;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Cash drawer movement payload, with optional supervisor credentials for
 * large cash-outs (or reversals of large cash-ins).
 */
final readonly class ShiftCashMovementData
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    public function __construct(
        public string $type,
        public string $category,
        public string $amount,
        public string $reason,
        public ?string $referenceNote = null,
        public ?string $approvalUsername = null,
        #[SensitiveParameter]
        public ?string $approvalPin = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['type', 'category', 'amount', 'reason'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        $type = strtoupper(trim((string) $data['type']));

        if (! in_array($type, CashierShiftCashMovement::TYPES, true)) {
            throw new InvalidArgumentException('The movement type must be CASH_IN or CASH_OUT.');
        }

        $amount = trim((string) $data['amount']);

        if (preg_match(self::MONEY_PATTERN, $amount) !== 1 || bccomp($amount, '0', 2) <= 0) {
            throw new InvalidArgumentException('The amount must be greater than zero with at most two decimals.');
        }

        return new self(
            type: $type,
            category: trim((string) $data['category']),
            amount: $amount,
            reason: trim((string) $data['reason']),
            referenceNote: isset($data['reference_note']) ? trim((string) $data['reference_note']) : null,
            approvalUsername: isset($data['approval_username']) ? trim((string) $data['approval_username']) : null,
            approvalPin: isset($data['approval_pin']) ? (string) $data['approval_pin'] : null,
        );
    }
}
