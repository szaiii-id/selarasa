<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\PaymentLineData;
use App\DTOs\Payment\ProcessedPaymentLine;
use App\DTOs\Payment\ProcessedPayments;
use App\Exceptions\PaymentValidationException;
use App\Models\OrderPayment;
use App\Models\OutletPaymentSetting;
use App\Support\BcMath;

/**
 * Sequential multi-leg tender processor for partially paid orders
 * (PRD-SR-PAY-002 §4.2, DL-MIX1-01/02).
 *
 * Manual legs never round the bill: cash applies the requested amount (or
 * the remaining balance when tendered in full) and records change separately.
 */
final class TenderProcessor
{
    public static function normalizeMethod(string $method): string
    {
        $normalized = strtolower(trim($method));

        return match ($normalized) {
            'edc' => OrderPayment::METHOD_EDC_DEBIT,
            'qris_static', 'manual_qris' => OrderPayment::METHOD_QRIS,
            'transfer' => OrderPayment::METHOD_BANK_TRANSFER,
            default => $normalized,
        };
    }

    /**
     * @param  list<PaymentLineData>  $lines
     */
    public function processPartial(
        array $lines,
        string $remainingAmount,
        OutletPaymentSetting $settings,
    ): ProcessedPayments {
        if ($lines === []) {
            throw PaymentValidationException::noLines();
        }

        if (count($lines) > max(1, (int) $settings->max_split_payments)) {
            throw PaymentValidationException::tooManyLines((int) $settings->max_split_payments);
        }

        $remaining = BcMath::round($remainingAmount, BcMath::MONEY_SCALE);

        if (bccomp($remaining, '0', BcMath::MONEY_SCALE) <= 0) {
            throw PaymentValidationException::invalidAmount();
        }

        $enabled = $settings->enabled_payment_methods ?? [];
        $processed = [];
        $totalApplied = '0.00';
        $seenCash = false;

        foreach ($lines as $line) {
            $method = self::normalizeMethod($line->paymentMethod);

            if (! in_array($method, OrderPayment::DIRECT_METHODS, true)) {
                throw PaymentValidationException::invalidMethod($line->paymentMethod);
            }

            if (! in_array($method, $enabled, true)) {
                throw PaymentValidationException::methodDisabled($method);
            }

            $this->validateLineMetadata($line, $method, $settings);

            $requested = BcMath::round($line->amount, BcMath::MONEY_SCALE);

            if (bccomp($requested, '0', BcMath::MONEY_SCALE) <= 0) {
                throw PaymentValidationException::invalidAmount();
            }

            if (bccomp($remaining, '0', BcMath::MONEY_SCALE) <= 0) {
                throw PaymentValidationException::exceedsRemaining($remaining, $requested);
            }

            if ($method === OrderPayment::METHOD_CASH) {
                if ($seenCash) {
                    throw PaymentValidationException::duplicateCash();
                }

                $seenCash = true;

                $tenderedRaw = $line->cashReceived;
                $tendered = $tenderedRaw !== null && trim($tenderedRaw) !== ''
                    ? BcMath::round($tenderedRaw, BcMath::MONEY_SCALE)
                    : $requested;

                $applied = bccomp($requested, $remaining, BcMath::MONEY_SCALE) > 0
                    ? $remaining
                    : $requested;

                if (bccomp($tendered, $applied, BcMath::MONEY_SCALE) < 0) {
                    throw PaymentValidationException::insufficientCashTendered();
                }

                $change = BcMath::round(bcsub($tendered, $applied, BcMath::SCALE), BcMath::MONEY_SCALE);
                $cashReceived = $tendered;
            } else {
                if (bccomp($requested, $remaining, BcMath::MONEY_SCALE) > 0) {
                    throw PaymentValidationException::exceedsRemaining($remaining, $requested);
                }

                $applied = $requested;
                $change = '0.00';
                $cashReceived = null;
            }

            $remaining = BcMath::round(bcsub($remaining, $applied, BcMath::SCALE), BcMath::MONEY_SCALE);
            $totalApplied = bcadd($totalApplied, $applied, BcMath::MONEY_SCALE);

            $processed[] = new ProcessedPaymentLine(
                paymentMethod: $method,
                provider: OrderPayment::PROVIDER_MANUAL,
                paymentStatus: OrderPayment::STATUS_CAPTURED,
                amount: $applied,
                cashReceived: $cashReceived,
                changeAmount: $change,
                externalReference: null,
                referenceNumber: $line->referenceNumber,
                issuerLabel: $line->issuerLabel,
                cardLast4: $line->cardLast4,
            );
        }

        return new ProcessedPayments(
            lines: $processed,
            roundingAmount: '0.00',
            totalPaid: BcMath::round($totalApplied, BcMath::MONEY_SCALE),
        );
    }

    public function validateLineMetadata(PaymentLineData $line, string $method, OutletPaymentSetting $settings): void
    {
        $isEdc = in_array($method, [OrderPayment::METHOD_EDC_DEBIT, OrderPayment::METHOD_EDC_CREDIT], true);

        if ($line->cardLast4 !== null && (! $isEdc || preg_match('/^[0-9]{4}$/', $line->cardLast4) !== 1)) {
            throw PaymentValidationException::invalidCardLast4();
        }

        if ($line->referenceNumber !== null && mb_strlen($line->referenceNumber) > 64) {
            throw PaymentValidationException::invalidReference();
        }

        if ($line->issuerLabel !== null && mb_strlen($line->issuerLabel) > 32) {
            throw PaymentValidationException::invalidReference();
        }

        $referenceRequired = ($isEdc && $settings->require_reference_for_edc)
            || ($method === OrderPayment::METHOD_BANK_TRANSFER && $settings->require_reference_for_transfer);

        if ($referenceRequired && ($line->referenceNumber === null || $line->referenceNumber === '')) {
            throw PaymentValidationException::referenceRequired($method);
        }
    }
}
