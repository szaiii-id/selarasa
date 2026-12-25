<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\PaymentIntent;
use App\Support\BcMath;

/**
 * Single source of truth for capture / terminal transitions on a locked
 * `payment_intents` row (PRD-SR-PAY-003 §5.2, §6.2).
 */
final class PaymentIntentCaptureService
{
    public const ACTION_CAPTURE = 'capture';

    public const ACTION_UNSETTLED = 'unsettled';

    public const ACTION_IGNORED = 'ignored';

    public const ACTION_ANOMALY = 'anomaly';

    /**
     * @return array{action: string, reason: ?string}
     */
    public function applyCapture(PaymentIntent $intent, string $grossAmount, ?string $externalPaymentId): array
    {
        $capturedAmount = BcMath::round($grossAmount, BcMath::MONEY_SCALE);
        $externalTouched = false;

        if ($intent->external_payment_id === null
            && $externalPaymentId !== null
            && trim($externalPaymentId) !== '') {
            $intent->external_payment_id = trim($externalPaymentId);
            $externalTouched = true;
        }

        if (in_array($intent->status, PaymentIntent::CAPTURED_STATUSES, true)) {
            if ($externalTouched) {
                $intent->version = (int) $intent->version + 1;
                $intent->save();
            }

            $existingCaptured = $intent->captured_amount;

            if ($existingCaptured === null
                || bccomp($capturedAmount, $existingCaptured, BcMath::MONEY_SCALE) !== 0) {
                return ['action' => self::ACTION_ANOMALY, 'reason' => 'duplicate_capture_amount_anomaly'];
            }

            return ['action' => self::ACTION_IGNORED, 'reason' => 'already_captured_or_settled'];
        }

        $previousStatus = $intent->status;
        $intent->captured_amount = $capturedAmount;
        $intent->captured_at = now();

        if ($previousStatus === PaymentIntent::STATUS_PENDING) {
            if (bccomp($capturedAmount, (string) $intent->amount, BcMath::MONEY_SCALE) !== 0) {
                $intent->status = PaymentIntent::STATUS_CAPTURED_UNSETTLED;
                $intent->unsettled_reason = 'amount_mismatch';
                $intent->unsettled_detail = "Captured amount {$capturedAmount} does not match the intent amount {$intent->amount}.";
                $action = self::ACTION_UNSETTLED;
                $reason = 'amount_mismatch';
            } else {
                $intent->status = PaymentIntent::STATUS_CAPTURED;
                $action = self::ACTION_CAPTURE;
                $reason = null;
            }
        } else {
            // Late capture after expired/cancelled/failed goes straight to
            // captured_unsettled and never passes through captured.
            $intent->status = PaymentIntent::STATUS_CAPTURED_UNSETTLED;
            $intent->unsettled_reason = 'late_capture_after_terminal';
            $intent->unsettled_detail = "Capture arrived after the intent was {$previousStatus}.";
            $action = self::ACTION_UNSETTLED;
            $reason = 'late_capture_after_terminal';
        }

        $intent->version = (int) $intent->version + 1;
        $intent->save();

        return ['action' => $action, 'reason' => $reason];
    }

    public function applyProviderTerminal(
        PaymentIntent $intent,
        string $targetStatus,
        ?string $failureReason = null,
        ?string $cancelledByUserId = null,
    ): bool {
        if ($intent->status !== PaymentIntent::STATUS_PENDING) {
            return false;
        }

        $intent->status = $targetStatus;

        if ($failureReason !== null) {
            $intent->failure_reason = $failureReason;
        }

        if ($targetStatus === PaymentIntent::STATUS_CANCELLED) {
            $intent->cancelled_at = now();

            if ($cancelledByUserId !== null) {
                $intent->cancelled_by_user_id = $cancelledByUserId;
            }
        }

        $intent->version = (int) $intent->version + 1;
        $intent->save();

        return true;
    }
}
