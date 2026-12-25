<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Payment\PaymentSettlementOutcome;
use App\Models\PaymentEventDispatch;
use App\Models\PaymentIntent;
use App\Services\Payment\PaymentIntentSettlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Crash recovery for captured intents that never settled
 * (PRD-SR-PAY-003 §12). Scans retry dispatches, stale pending/processing
 * dispatches, and the direct captured-intent safety net.
 */
class RetryPaymentIntentSettlements extends Command
{
    protected $signature = 'payment:intents:retry-settlement';

    protected $description = 'Retry settlement for captured payment intents missing an order';

    public function handle(PaymentIntentSettlementService $settlement): int
    {
        $staleCutoff = now()->subSeconds(60);
        /** @var array<int, int|null> $targets intent_id => dispatch_id */
        $targets = [];

        $retryDispatches = PaymentEventDispatch::query()
            ->where('status', PaymentEventDispatch::STATUS_RETRY_SCHEDULED)
            ->where(function ($query): void {
                $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
            })
            ->whereNotNull('payment_intent_id')
            ->orderBy('id')
            ->get(['id', 'payment_intent_id']);

        foreach ($retryDispatches as $dispatch) {
            $intentId = (int) $dispatch->payment_intent_id;

            if (! isset($targets[$intentId])) {
                $targets[$intentId] = (int) $dispatch->id;
            }
        }

        $staleDispatches = PaymentEventDispatch::query()
            ->whereIn('status', [PaymentEventDispatch::STATUS_PENDING, PaymentEventDispatch::STATUS_PROCESSING])
            ->where('updated_at', '<=', $staleCutoff)
            ->whereNotNull('payment_intent_id')
            ->orderBy('id')
            ->get(['id', 'payment_intent_id']);

        foreach ($staleDispatches as $dispatch) {
            $intentId = (int) $dispatch->payment_intent_id;

            if (! isset($targets[$intentId])) {
                $targets[$intentId] = (int) $dispatch->id;
            }
        }

        $safetyNetIds = PaymentIntent::query()
            ->where('status', PaymentIntent::STATUS_CAPTURED)
            ->whereNull('settled_order_id')
            ->where('captured_at', '<=', $staleCutoff)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach ($safetyNetIds as $intentId) {
            $intentId = (int) $intentId;

            if (! array_key_exists($intentId, $targets)) {
                $targets[$intentId] = null;
            }
        }

        $settled = 0;
        $unsettled = 0;
        $retried = 0;

        foreach ($targets as $intentId => $dispatchId) {
            $intent = PaymentIntent::query()->find($intentId);

            if (! $intent instanceof PaymentIntent) {
                continue;
            }

            if ($intent->status !== PaymentIntent::STATUS_CAPTURED || $intent->settled_order_id !== null) {
                $settlement->settleCapturedIntent($intentId, $dispatchId);

                continue;
            }

            try {
                $outcome = $settlement->settleCapturedIntent($intentId, $dispatchId);

                if ($outcome->outcome === PaymentSettlementOutcome::OUTCOME_SETTLED) {
                    $settled++;
                } elseif ($outcome->outcome === PaymentSettlementOutcome::OUTCOME_UNSETTLED) {
                    $unsettled++;
                }
            } catch (Throwable $exception) {
                $retried++;

                if ($dispatchId !== null) {
                    DB::table('payment_event_dispatches')
                        ->where('id', $dispatchId)
                        ->update([
                            'status' => PaymentEventDispatch::STATUS_RETRY_SCHEDULED,
                            'attempts' => DB::raw('attempts + 1'),
                            'last_error_code' => 'settlement_retry',
                            'last_error_message' => mb_substr($exception->getMessage(), 0, 2000),
                            'next_retry_at' => now()->addSeconds(60),
                            'updated_at' => now(),
                        ]);
                }
            }
        }

        $this->info("Settled {$settled}, captured_unsettled {$unsettled}, retry scheduled {$retried}.");

        return self::SUCCESS;
    }
}
