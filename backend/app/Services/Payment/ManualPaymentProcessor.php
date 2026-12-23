<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\PaymentProcessorInterface;
use App\DTOs\Payment\PaymentContext;
use App\DTOs\Payment\PaymentLineData;
use App\DTOs\Payment\ProcessedPaymentLine;
use App\DTOs\Payment\ProcessedPayments;
use App\Exceptions\PaymentConfigChangedException;
use App\Exceptions\PaymentValidationException;
use App\Models\OrderPayment;
use App\Models\OutletPaymentSetting;
use App\Models\SalesChannel;
use App\Support\BcMath;

/**
 * Manual payment rail (cash, QRIS static, EDC, transfer) with optional cash
 * rounding (PRD-SR-PAY-002).
 *
 * The processor is stateless and never touches the database: settings and the
 * channel type come from the caller's locked context.
 */
final class ManualPaymentProcessor implements PaymentProcessorInterface
{
    public function __construct(
        private readonly CashRoundingCalculator $rounding,
    ) {}

    public function process(PaymentContext $context): ProcessedPayments
    {
        if ($context->lines === []) {
            throw PaymentValidationException::noLines();
        }

        $grandTotal = BcMath::round($context->grandTotal, BcMath::MONEY_SCALE);

        if ($context->channelType === SalesChannel::TYPE_AGGREGATOR) {
            return $this->processAggregator($context, $grandTotal);
        }

        return $this->processDirect($context, $grandTotal);
    }

    private function processAggregator(PaymentContext $context, string $grandTotal): ProcessedPayments
    {
        if (count($context->lines) !== 1
            || $context->lines[0]->paymentMethod !== OrderPayment::METHOD_EXTERNAL_AGGREGATOR) {
            throw PaymentValidationException::invalidAggregator();
        }

        $line = $context->lines[0];

        if (bccomp(BcMath::round($line->amount, BcMath::MONEY_SCALE), $grandTotal, BcMath::MONEY_SCALE) !== 0) {
            throw PaymentValidationException::totalMismatch();
        }

        $reference = trim((string) $line->externalReference);

        if ($reference === '' || mb_strlen($reference) > 64) {
            throw PaymentValidationException::aggregatorReferenceRequired();
        }

        return new ProcessedPayments(
            lines: [new ProcessedPaymentLine(
                paymentMethod: OrderPayment::METHOD_EXTERNAL_AGGREGATOR,
                provider: OrderPayment::PROVIDER_MANUAL,
                paymentStatus: OrderPayment::STATUS_CAPTURED,
                amount: $grandTotal,
                cashReceived: null,
                changeAmount: '0.00',
                externalReference: $reference,
                referenceNumber: null,
                issuerLabel: null,
                cardLast4: null,
            )],
            roundingAmount: '0.00',
            totalPaid: $grandTotal,
        );
    }

    private function processDirect(PaymentContext $context, string $grandTotal): ProcessedPayments
    {
        $settings = $context->settings;

        if ($context->expectedRoundingMode !== null
            && $context->expectedRoundingMode !== ''
            && $context->expectedRoundingMode !== $settings->cash_rounding_mode) {
            throw PaymentConfigChangedException::make(
                $context->expectedRoundingMode,
                $settings->cash_rounding_mode,
            );
        }

        if (count($context->lines) > $settings->max_split_payments) {
            throw PaymentValidationException::tooManyLines($settings->max_split_payments);
        }

        $enabled = $settings->enabled_payment_methods ?? [];
        $cashLine = null;
        $nonCashTotal = '0';

        foreach ($context->lines as $line) {
            if (! in_array($line->paymentMethod, OrderPayment::DIRECT_METHODS, true)) {
                throw PaymentValidationException::invalidMethod($line->paymentMethod);
            }

            if (! in_array($line->paymentMethod, $enabled, true)) {
                throw PaymentValidationException::methodDisabled($line->paymentMethod);
            }

            if (bccomp(BcMath::round($line->amount, BcMath::MONEY_SCALE), '0', BcMath::MONEY_SCALE) <= 0) {
                throw PaymentValidationException::invalidAmount();
            }

            $this->validateLineMetadata($line, $settings);

            if ($line->paymentMethod === OrderPayment::METHOD_CASH) {
                if ($cashLine !== null) {
                    throw PaymentValidationException::duplicateCash();
                }

                $cashLine = $line;
            } else {
                $nonCashTotal = bcadd($nonCashTotal, $line->amount, BcMath::SCALE);
            }
        }

        $roundingAmount = '0.00';

        if ($cashLine !== null) {
            if (bccomp($nonCashTotal, $grandTotal, BcMath::MONEY_SCALE) >= 0) {
                throw PaymentValidationException::nonCashExceedsTotal();
            }

            $remainder = bcsub($grandTotal, $nonCashTotal, BcMath::SCALE);
            $result = $this->rounding->calculate($remainder, $settings->cash_rounding_mode);

            if (bccomp(BcMath::round($cashLine->amount, BcMath::MONEY_SCALE), $result->roundedAmount, BcMath::MONEY_SCALE) !== 0) {
                throw PaymentValidationException::totalMismatch();
            }

            $received = $cashLine->cashReceived !== null
                ? BcMath::round($cashLine->cashReceived, BcMath::MONEY_SCALE)
                : '';

            if ($received === '' || bccomp($received, $result->roundedAmount, BcMath::MONEY_SCALE) < 0) {
                throw PaymentValidationException::insufficientCashTendered();
            }

            $change = bcsub($received, $result->roundedAmount, BcMath::MONEY_SCALE);
            $roundingAmount = $result->roundingAmount;
        } else {
            if (bccomp($nonCashTotal, $grandTotal, BcMath::MONEY_SCALE) !== 0) {
                throw PaymentValidationException::totalMismatch();
            }

            $change = '0.00';
            $received = null;
        }

        $lines = [];
        $sum = '0';

        foreach ($context->lines as $line) {
            $isCash = $line->paymentMethod === OrderPayment::METHOD_CASH;
            $amount = $isCash
                ? $this->roundedCashAmount($line, $grandTotal, $nonCashTotal, $settings)
                : BcMath::round($line->amount, BcMath::MONEY_SCALE);

            $sum = bcadd($sum, $amount, BcMath::SCALE);

            $lines[] = new ProcessedPaymentLine(
                paymentMethod: $line->paymentMethod,
                provider: OrderPayment::PROVIDER_MANUAL,
                paymentStatus: OrderPayment::STATUS_CAPTURED,
                amount: $amount,
                cashReceived: $isCash ? $received : null,
                changeAmount: $isCash ? $change : '0.00',
                externalReference: null,
                referenceNumber: $line->referenceNumber,
                issuerLabel: $line->issuerLabel,
                cardLast4: $line->cardLast4,
            );
        }

        $totalPaid = bcadd($grandTotal, $roundingAmount, BcMath::MONEY_SCALE);

        if (bccomp($sum, $totalPaid, BcMath::MONEY_SCALE) !== 0) {
            throw PaymentValidationException::totalMismatch();
        }

        return new ProcessedPayments($lines, $roundingAmount, $totalPaid);
    }

    private function roundedCashAmount(
        PaymentLineData $line,
        string $grandTotal,
        string $nonCashTotal,
        OutletPaymentSetting $settings,
    ): string {
        return $this->rounding
            ->calculate(bcsub($grandTotal, $nonCashTotal, BcMath::SCALE), $settings->cash_rounding_mode)
            ->roundedAmount;
    }

    private function validateLineMetadata(PaymentLineData $line, OutletPaymentSetting $settings): void
    {
        $isEdc = in_array($line->paymentMethod, [OrderPayment::METHOD_EDC_DEBIT, OrderPayment::METHOD_EDC_CREDIT], true);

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
            || ($line->paymentMethod === OrderPayment::METHOD_BANK_TRANSFER && $settings->require_reference_for_transfer);

        if ($referenceRequired && ($line->referenceNumber === null || $line->referenceNumber === '')) {
            throw PaymentValidationException::referenceRequired($line->paymentMethod);
        }
    }
}
