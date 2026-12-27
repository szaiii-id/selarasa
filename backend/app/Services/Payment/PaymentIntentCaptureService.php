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

    public const ACTION_REVIEW = 'review';

    /**
     * @return array{action: string, reason: ?string}
     */
    public function applyCapture(
        PaymentIntent $intent,
        string $grossAmount,
        ?string $externalPaymentId,
        ?string $fraudStatus = null,
        ?string $maskedCard = null,
        ?string $cardType = null,
        ?string $cardBank = null,
        ?string $approvalCode = null,
    ): array {
        $capturedAmount = BcMath::round($grossAmount, BcMath::MONEY_SCALE);
        $touched = false;

        if ($intent->external_payment_id === null
            && $externalPaymentId !== null
            && trim($externalPaymentId) !== '') {
            $intent->external_payment_id = trim($externalPaymentId);
            $touched = true;
        }

        $touched = $this->applyCardMetadata(
            $intent,
            $fraudStatus,
            $maskedCard,
            $cardType,
            $cardBank,
            $approvalCode,
        ) || $touched;

        if (in_array($intent->status, PaymentIntent::CAPTURED_STATUSES, true)) {
            if ($touched) {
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

        if (in_array($previousStatus, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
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

    /**
     * Record a 3DS/FDS challenge without writing captured_amount/captured_at.
     *
     * @return array{action: string, reason: ?string}
     */
    public function applyCaptureReview(
        PaymentIntent $intent,
        ?string $externalPaymentId,
        ?string $maskedCard = null,
        ?string $cardType = null,
        ?string $cardBank = null,
        ?string $approvalCode = null,
    ): array {
        $touched = false;

        if ($intent->external_payment_id === null
            && $externalPaymentId !== null
            && trim($externalPaymentId) !== '') {
            $intent->external_payment_id = trim($externalPaymentId);
            $touched = true;
        }

        $touched = $this->applyCardMetadata(
            $intent,
            'challenge',
            $maskedCard,
            $cardType,
            $cardBank,
            $approvalCode,
        ) || $touched;

        if ($intent->status === PaymentIntent::STATUS_PENDING_REVIEW) {
            if ($touched) {
                $intent->version = (int) $intent->version + 1;
                $intent->save();
            }

            return ['action' => self::ACTION_IGNORED, 'reason' => 'already_pending_review'];
        }

        if ($intent->status !== PaymentIntent::STATUS_PENDING) {
            if ($touched) {
                $intent->version = (int) $intent->version + 1;
                $intent->save();
            }

            return ['action' => self::ACTION_IGNORED, 'reason' => 'not_reviewable'];
        }

        $intent->status = PaymentIntent::STATUS_PENDING_REVIEW;
        $intent->fraud_status = 'challenge';
        $intent->version = (int) $intent->version + 1;
        $intent->save();

        return ['action' => self::ACTION_REVIEW, 'reason' => null];
    }

    public function applyProviderTerminal(
        PaymentIntent $intent,
        string $targetStatus,
        ?string $failureReason = null,
        ?string $cancelledByUserId = null,
        ?string $fraudStatus = null,
    ): bool {
        if (! in_array($intent->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
            return false;
        }

        $intent->status = $targetStatus;

        if ($failureReason !== null) {
            $intent->failure_reason = $failureReason;
        }

        if ($fraudStatus !== null
            && in_array($fraudStatus, ['accept', 'challenge', 'deny'], true)
            && ($intent->fraud_status === null
                || ($intent->fraud_status === 'challenge' && in_array($fraudStatus, ['accept', 'deny'], true)))) {
            $intent->fraud_status = $fraudStatus;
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

    private function applyCardMetadata(
        PaymentIntent $intent,
        ?string $fraudStatus,
        ?string $maskedCard,
        ?string $cardType,
        ?string $cardBank,
        ?string $approvalCode,
    ): bool {
        $touched = false;

        if ($fraudStatus !== null
            && in_array($fraudStatus, ['accept', 'challenge', 'deny'], true)
            && ($intent->fraud_status === null
                || ($intent->fraud_status === 'challenge' && in_array($fraudStatus, ['accept', 'deny'], true)))) {
            if ($intent->fraud_status !== $fraudStatus) {
                $intent->fraud_status = $fraudStatus;
                $touched = true;
            }
        }

        foreach ([
            'masked_card' => $maskedCard,
            'card_type' => $cardType,
            'card_bank' => $cardBank,
            'approval_code' => $approvalCode,
        ] as $field => $value) {
            if ($value !== null && trim($value) !== '' && $intent->{$field} === null) {
                $intent->{$field} = mb_substr(trim($value), 0, 40);
                $touched = true;
            }
        }

        return $touched;
    }
}
