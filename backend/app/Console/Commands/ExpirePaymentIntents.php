<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Payment\GatewayStatusResult;
use App\Models\PaymentIntent;
use App\Services\Payment\PaymentIntentBlockerService;
use App\Services\Payment\PaymentIntentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Crash recovery + lazy expiry sweep for pending payment intents
 * (PRD-SR-PAY-003 §12).
 */
class ExpirePaymentIntents extends Command
{
    protected $signature = 'payment:intents:expire';

    protected $description = 'Expire timed-out pending payment intents and recover stale intents without a QR string';

    public function handle(
        GatewayClientInterface $gateway,
        PaymentIntentService $intents,
    ): int {
        $localCutoff = now()->subSeconds(PaymentIntentBlockerService::GRACE_SECONDS);
        $staleCutoff = now()->subSeconds(60);
        $expired = 0;
        $recovered = 0;

        $dueIds = PaymentIntent::query()
            ->where('status', PaymentIntent::STATUS_PENDING)
            ->where('is_shift_bound', true)
            ->where('payment_method', PaymentIntent::METHOD_QRIS)
            ->whereRaw('LEAST(expires_at, COALESCE(provider_expires_at, expires_at)) <= ?', [$localCutoff])
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach ($dueIds as $id) {
            $didExpire = DB::transaction(function () use ($id, $localCutoff): bool {
                $intent = PaymentIntent::query()->whereKey($id)->lockForUpdate()->first();

                if (! $intent instanceof PaymentIntent || $intent->status !== PaymentIntent::STATUS_PENDING) {
                    return false;
                }

                $effective = $intent->expires_at;

                if ($intent->provider_expires_at !== null && $intent->provider_expires_at->lessThan($effective)) {
                    $effective = $intent->provider_expires_at;
                }

                if ($effective->greaterThan($localCutoff)) {
                    return false;
                }

                $intent->status = PaymentIntent::STATUS_EXPIRED;
                $intent->failure_reason = 'lazy_expired';
                $intent->version = (int) $intent->version + 1;
                $intent->save();

                return true;
            });

            if ($didExpire) {
                $expired++;
            }
        }

        $staleIds = PaymentIntent::query()
            ->where('status', PaymentIntent::STATUS_PENDING)
            ->where('is_shift_bound', true)
            ->where('payment_method', PaymentIntent::METHOD_QRIS)
            ->whereNull('qr_string')
            ->where('created_at', '<=', $staleCutoff)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach ($staleIds as $id) {
            $intent = PaymentIntent::query()->whereKey($id)->first();

            if (! $intent instanceof PaymentIntent || $intent->status !== PaymentIntent::STATUS_PENDING) {
                continue;
            }

            try {
                $status = $gateway->fetchStatus($intent->merchant_order_id, $intent->credential_profile_key);
            } catch (Throwable) {
                $status = null;
            }

            if ($status !== null && $status->status === GatewayStatusResult::STATUS_CAPTURED) {
                $intents->applyCapturedStatus(
                    (int) $intent->id,
                    $status->capturedAmount ?? (string) $intent->amount,
                    $status->externalPaymentId,
                );
                $recovered++;

                continue;
            }

            if ($status !== null && $status->status === GatewayStatusResult::STATUS_FAILED) {
                $intents->applyTerminalStatus((int) $intent->id, PaymentIntent::STATUS_FAILED, 'provider_create_failed');
                $recovered++;

                continue;
            }

            if ($status !== null && $status->status === GatewayStatusResult::STATUS_EXPIRED) {
                $intents->applyTerminalStatus((int) $intent->id, PaymentIntent::STATUS_EXPIRED, 'provider_expired');
                $recovered++;

                continue;
            }

            if ($status !== null && $status->status === GatewayStatusResult::STATUS_CANCELLED) {
                $intents->applyTerminalStatus((int) $intent->id, PaymentIntent::STATUS_CANCELLED);
                $recovered++;

                continue;
            }

            // No usable provider status: close the stale pending row so the
            // bill/shift blockers are released.
            $intents->applyTerminalStatus(
                (int) $intent->id,
                $status === null ? PaymentIntent::STATUS_FAILED : PaymentIntent::STATUS_EXPIRED,
                $status === null ? 'provider_create_timeout' : 'charge_creation_incomplete',
            );
            $recovered++;
        }

        $this->info("Expired {$expired} pending payment intent(s); recovered {$recovered} stale intent(s).");

        return self::SUCCESS;
    }
}
