<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\Contracts\Repositories\OutletReconciliationSettingRepositoryInterface;
use App\DTOs\ShiftCashMovementData;
use App\Enums\Role;
use App\Exceptions\CashMovementReversalException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientDrawerCashException;
use App\Exceptions\ShiftNotOpenException;
use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\OutletReconciliationSetting;
use App\Models\User;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Cash drawer ledger: CASH_IN / CASH_OUT entries and their compensating
 * reversals (PRD-SR-SHF-002).
 *
 * Lock order: the cashier_shifts row is always locked first, then the ledger
 * row being reversed, matching the global order of the PRD.
 */
final class CashMovementService
{
    public function __construct(
        private readonly ShiftReconciliationService $reconciliation,
        private readonly SupervisorPinVerifier $supervisorPins,
        private readonly OutletReconciliationSettingRepositoryInterface $settings,
    ) {}

    /**
     * @return Collection<int, CashierShiftCashMovement>
     */
    public function listForShift(CashierShift $shift): Collection
    {
        return CashierShiftCashMovement::query()
            ->where('cashier_shift_id', $shift->id)
            ->with(['createdBy:id,name,username', 'approvedBy:id,name,username'])
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();
    }

    public function record(
        CashierShift $shift,
        ShiftCashMovementData $data,
        User $actor,
        string $idempotencyKey,
    ): CashierShiftCashMovement {
        $fingerprint = RequestFingerprint::make([
            'cashier_shift_id' => (int) $shift->id,
            'actor_user_id' => (string) $actor->id,
            'type' => $data->type,
            'category' => $data->category,
            'amount' => BcMath::round($data->amount, BcMath::MONEY_SCALE),
            'reason' => $data->reason,
            'reference_note' => $data->referenceNote,
        ]);

        $existing = CashierShiftCashMovement::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        $settings = $this->settings->forOutlet((int) $shift->outlet_id);
        $approver = $this->requiresApproval($settings, $data->type, $data->amount, $actor)
            ? $this->supervisorPins->verify($data->approvalUsername, $data->approvalPin, (int) $shift->outlet_id)
            : null;

        try {
            return DB::transaction(function () use ($shift, $data, $actor, $idempotencyKey, $fingerprint, $approver): CashierShiftCashMovement {
                $locked = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== CashierShift::STATUS_OPEN) {
                    throw new ShiftNotOpenException;
                }

                if ($approver !== null) {
                    $this->supervisorPins->assertStillAuthorized($approver, (int) $shift->outlet_id);
                }

                $t = now();
                $settings = $this->settings->forOutlet((int) $locked->outlet_id);

                // Re-check after the lock: a threshold change must not let a
                // large cash-out through without approval.
                if ($approver === null && $this->requiresApproval($settings, $data->type, $data->amount, $actor)) {
                    $this->supervisorPins->verify($data->approvalUsername, $data->approvalPin, (int) $locked->outlet_id);
                }

                if ($data->type === CashierShiftCashMovement::TYPE_CASH_OUT && (bool) $settings->enforce_cash_out_balance_guard) {
                    $this->assertDrawerCanCover($locked, $data->amount, $t);
                }

                return CashierShiftCashMovement::query()->create([
                    'outlet_id' => $locked->outlet_id,
                    'cashier_shift_id' => $locked->id,
                    'type' => $data->type,
                    'category' => $data->category,
                    'amount' => BcMath::round($data->amount, BcMath::MONEY_SCALE),
                    'reason' => $data->reason,
                    'reference_note' => $data->referenceNote,
                    'reverses_movement_id' => null,
                    'created_by_user_id' => $actor->id,
                    'approved_by_user_id' => $approver?->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'occurred_at' => $t,
                ]);
            });
        } catch (QueryException $exception) {
            return $this->resolveCollision($exception, $idempotencyKey, $fingerprint);
        }
    }

    public function reverse(
        int $movementId,
        string $reason,
        string $idempotencyKey,
        User $actor,
        ?string $approvalUsername,
        #[SensitiveParameter] ?string $approvalPin,
    ): CashierShiftCashMovement {
        $original = CashierShiftCashMovement::query()->find($movementId);

        if ($original === null) {
            throw (new ModelNotFoundException)->setModel(CashierShiftCashMovement::class, [$movementId]);
        }

        $fingerprint = RequestFingerprint::make([
            'cashier_shift_id' => (int) $original->cashier_shift_id,
            'actor_user_id' => (string) $actor->id,
            'movement_id' => (int) $original->id,
            'reason' => trim($reason),
        ]);

        $existing = CashierShiftCashMovement::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        $settings = $this->settings->forOutlet((int) $original->outlet_id);
        $needsApproval = $this->reversalRequiresApproval($settings, $original, $actor);
        $approver = $needsApproval
            ? $this->supervisorPins->verify($approvalUsername, $approvalPin, (int) $original->outlet_id)
            : null;

        try {
            return DB::transaction(function () use ($movementId, $reason, $idempotencyKey, $actor, $fingerprint, $approver): CashierShiftCashMovement {
                // Shift first (global lock order), then the ledger row.
                $original = CashierShiftCashMovement::query()->findOrFail($movementId);
                $shift = CashierShift::query()->whereKey($original->cashier_shift_id)->lockForUpdate()->firstOrFail();

                if ($shift->status !== CashierShift::STATUS_OPEN) {
                    throw new ShiftNotOpenException;
                }

                $locked = CashierShiftCashMovement::query()->whereKey($movementId)->lockForUpdate()->firstOrFail();

                if ($locked->reverses_movement_id !== null) {
                    throw CashMovementReversalException::cannotReverseReversal();
                }

                if (CashierShiftCashMovement::query()->where('reverses_movement_id', $locked->id)->exists()) {
                    throw CashMovementReversalException::alreadyReversed();
                }

                if ($approver !== null) {
                    $this->supervisorPins->assertStillAuthorized($approver, (int) $shift->outlet_id);
                }

                $t = now();
                $type = $locked->type === CashierShiftCashMovement::TYPE_CASH_IN
                    ? CashierShiftCashMovement::TYPE_CASH_OUT
                    : CashierShiftCashMovement::TYPE_CASH_IN;

                $settings = $this->settings->forOutlet((int) $shift->outlet_id);

                if ($type === CashierShiftCashMovement::TYPE_CASH_OUT
                    && (bool) $settings->enforce_cash_out_balance_guard) {
                    $this->assertDrawerCanCover($shift, (string) $locked->amount, $t);
                }

                return CashierShiftCashMovement::query()->create([
                    'outlet_id' => $shift->outlet_id,
                    'cashier_shift_id' => $shift->id,
                    'type' => $type,
                    'category' => $locked->category,
                    'amount' => $locked->amount,
                    'reason' => mb_substr(trim($reason), 0, 255),
                    'reference_note' => $locked->reference_note,
                    'reverses_movement_id' => $locked->id,
                    'created_by_user_id' => $actor->id,
                    'approved_by_user_id' => $approver?->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'occurred_at' => $t,
                ]);
            });
        } catch (QueryException $exception) {
            return $this->resolveCollision($exception, $idempotencyKey, $fingerprint, reversal: true);
        }
    }

    private function requiresApproval(
        OutletReconciliationSetting $settings,
        string $type,
        string $amount,
        User $actor,
    ): bool {
        return $actor->role === Role::Cashier
            && $type === CashierShiftCashMovement::TYPE_CASH_OUT
            && bccomp(
                BcMath::round($amount, BcMath::MONEY_SCALE),
                BcMath::round((string) $settings->cash_out_approval_threshold, BcMath::MONEY_SCALE),
                BcMath::MONEY_SCALE,
            ) > 0;
    }

    private function reversalRequiresApproval(
        OutletReconciliationSetting $settings,
        CashierShiftCashMovement $original,
        User $actor,
    ): bool {
        return $original->type === CashierShiftCashMovement::TYPE_CASH_IN
            && $this->requiresApproval($settings, CashierShiftCashMovement::TYPE_CASH_OUT, (string) $original->amount, $actor);
    }

    private function assertDrawerCanCover(CashierShift $shift, string $outgoingAmount, CarbonInterface $t): void
    {
        $summary = $this->reconciliation->summarise($shift, $t);

        if (bccomp($outgoingAmount, $summary->expectedBalance, BcMath::MONEY_SCALE) > 0) {
            throw InsufficientDrawerCashException::make();
        }
    }

    private function replay(CashierShiftCashMovement $existing, string $fingerprint): CashierShiftCashMovement
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return $existing;
    }

    private function resolveCollision(
        QueryException $exception,
        string $idempotencyKey,
        string $fingerprint,
        bool $reversal = false,
    ): CashierShiftCashMovement {
        if ($exception->getCode() === '23505') {
            $existing = CashierShiftCashMovement::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                return $this->replay($existing, $fingerprint);
            }

            if ($reversal) {
                throw CashMovementReversalException::alreadyReversed();
            }
        }

        throw $exception;
    }
}
