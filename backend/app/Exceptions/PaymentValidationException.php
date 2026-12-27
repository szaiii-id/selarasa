<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A payment line failed domain validation. The code is stable for the POS,
 * the message stays human-readable.
 */
final class PaymentValidationException extends UnprocessableEntityHttpException implements DomainException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    private function __construct(private readonly string $errorCode, string $message, private readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function noLines(): self
    {
        return new self('no_payment_lines', 'At least one payment line is required.', ['payments' => ['At least one payment line is required.']]);
    }

    public static function invalidAggregator(): self
    {
        return new self('invalid_aggregator_payment', 'Aggregator channels require exactly one external_aggregator payment.', ['payments' => ['Aggregator channels require exactly one external_aggregator payment.']]);
    }

    public static function duplicateCash(): self
    {
        return new self('duplicate_cash_payment', 'Only one cash payment line is allowed.', ['payments' => ['Only one cash payment line is allowed.']]);
    }

    public static function tooManyLines(int $maximum): self
    {
        return new self('too_many_payment_lines', "At most {$maximum} payment lines are allowed.", ['payments' => ["At most {$maximum} payment lines are allowed."]]);
    }

    public static function nonCashExceedsTotal(): self
    {
        return new self('non_cash_exceeds_total', 'The non-cash total must be lower than the bill when cash is used.', ['payments' => ['The non-cash total must be lower than the bill when cash is used.']]);
    }

    public static function totalMismatch(): self
    {
        return new self('payment_total_mismatch', 'The payment total does not match the bill.', ['payments' => ['The payment total does not match the bill.']]);
    }

    public static function insufficientCashTendered(): self
    {
        return new self('insufficient_cash_tendered', 'The cash received is lower than the cash amount due.', ['payments' => ['The cash received is lower than the cash amount due.']]);
    }

    public static function methodDisabled(string $method): self
    {
        return new self('payment_method_disabled', "The payment method [{$method}] is disabled for this outlet.", ['payments' => ["The payment method [{$method}] is disabled for this outlet."]]);
    }

    public static function invalidMethod(string $method): self
    {
        return new self('invalid_payment_method', "The payment method [{$method}] is not supported.", ['payments' => ["The payment method [{$method}] is not supported."]]);
    }

    public static function invalidAmount(): self
    {
        return new self('invalid_payment_amount', 'Each payment amount must be greater than zero.', ['payments' => ['Each payment amount must be greater than zero.']]);
    }

    public static function referenceRequired(string $method): self
    {
        return new self('payment_reference_required', "A reference number is required for [{$method}].", ['payments' => ["A reference number is required for [{$method}]."]]);
    }

    public static function invalidReference(): self
    {
        return new self('invalid_payment_reference', 'The payment reference is invalid.', ['payments' => ['The payment reference is invalid.']]);
    }

    public static function invalidCardLast4(): self
    {
        return new self('invalid_card_last4', 'The card last4 must be exactly four digits.', ['payments' => ['The card last4 must be exactly four digits.']]);
    }

    public static function aggregatorReferenceRequired(): self
    {
        return new self('aggregator_reference_required', 'The external reference is required for aggregator payments.', ['payments' => ['The external reference is required for aggregator payments.']]);
    }

    public static function exceedsRemaining(string $remaining, string $attempted): self
    {
        return new self(
            'payment_exceeds_remaining',
            "The payment amount {$attempted} exceeds the remaining bill balance {$remaining}.",
            ['amount' => ["The payment amount {$attempted} exceeds the remaining bill balance {$remaining}."]],
        );
    }

    public static function edcVoidReferenceRequired(): self
    {
        return new self(
            'edc_void_reference_required',
            'An EDC leg requires a void reference or explicit physical EDC void confirmation before cancelling the payment session.',
            ['void_reference' => ['A void reference or edc_void_confirmed=true is required when EDC legs were recorded.']],
        );
    }

    public static function remainingRequired(): self
    {
        return new self(
            'payment_amount_required',
            'A positive payment amount is required.',
            ['amount' => ['A positive payment amount is required.']],
        );
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'errors' => $this->errors,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
