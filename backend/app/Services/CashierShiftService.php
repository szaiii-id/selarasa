<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Contracts\Repositories\OutletReconciliationSettingRepositoryInterface;
use App\Contracts\Repositories\OutletRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\CloseShiftData;
use App\DTOs\ForceCloseShiftData;
use App\DTOs\HandoverShiftData;
use App\DTOs\ReconcileShiftData;
use App\DTOs\ShiftCloseResult;
use App\DTOs\StartShiftData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\ReconciliationConflictException;
use App\Exceptions\ShiftAlreadyOpenException;
use App\Exceptions\ShiftNotOpenException;
use App\Exceptions\ShiftNotOwnedException;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\CashierShift;
use App\Models\CashierShiftReconciliation;
use App\Models\CashierShiftReconciliationNote;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Services\Payment\PaymentIntentBlockerService;
use App\Services\Shift\ShiftReconciliationService;
use App\Services\Shift\SupervisorPinVerifier;
use App\Support\BcMath;
use App\Support\OutletContext;
use App\Support\RequestFingerprint;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CashierShiftService
{
    public function __construct(
        protected CashierShiftRepositoryInterface $cashierShiftRepository,
        protected UserRepositoryInterface $userRepository,
        protected OutletContext $outletContext,
        protected ShiftReconciliationService $reconciliation,
        protected SupervisorPinVerifier $supervisorPins,
        protected OutletReconciliationSettingRepositoryInterface $reconciliationSettings,
        protected ?OutletAccessService $outletAccess = null,
        protected ?OutletRepositoryInterface $outletRepository = null,
        protected ?PaymentIntentBlockerService $paymentIntents = null,
    ) {}

    protected function outletAccess(): OutletAccessService
    {
        return $this->outletAccess ?? new OutletAccessService;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getPaginatedHistory(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        return $this->cashierShiftRepository->paginateHistory($perPage, $filters);
    }

    public function getActiveShiftForUser(string $userId): ?CashierShift
    {
        return $this->cashierShiftRepository->findOpenShiftByUser($userId);
    }

    /**
     * Any shift by id (open or closed), for X/Z-Report and closing notes.
     */
    public function findShift(int $shiftId): CashierShift
    {
        $shift = $this->cashierShiftRepository->findById($shiftId);

        if (! $shift) {
            throw (new ModelNotFoundException)->setModel(CashierShift::class, [$shiftId]);
        }

        return $shift;
    }

    /**
     * Start a new shift session for the POS.
     *
     * @throws Exception
     */
    public function startShift(string $userId, StartShiftData $data): CashierShift
    {
        $this->verifyUserPin($userId, $data->pinCode);

        if ($this->getActiveShiftForUser($userId) !== null) {
            throw new ShiftAlreadyOpenException('You already have an active shift session. Please close it before starting a new one.');
        }

        // Resolve outlet (backward-compatible: optional).
        $outletId = $data->outletId;

        $user = null;

        if ($outletId === null) {
            try {
                $outletId = $this->outletContext->id();
            } catch (\Throwable) {
                $user = $this->userRepository->findById($userId);

                if ($user === null || ! $user->is_active) {
                    throw new ConflictHttpException('no_assigned_outlet');
                }

                $outletId = $this->outletAccess()->defaultOutletId($user);
            }
        }

        if ($outletId === null) {
            throw new HttpException(403, 'no_assigned_outlet');
        }

        try {
            return DB::transaction(function () use ($userId, $data, $outletId): CashierShift {
                // Lock order (PRD §10): outlets -> users -> shifts -> cashier_shifts.
                $outlet = $this->outletRepository !== null
                    ? $this->outletRepository->findByIdForShare($outletId)
                    : Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

                if ($outlet === null) {
                    throw new ConflictHttpException('outlet_inactive');
                }

                if (! $outlet->is_active) {
                    throw new ConflictHttpException('outlet_inactive');
                }

                $lockedUser = $this->userRepository->findByIdForShare($userId);

                if ($lockedUser === null || ! $lockedUser->is_active) {
                    throw new HttpException(403, 'no_assigned_outlet');
                }

                if (! $this->outletAccess()->hasAccess($lockedUser, $outletId, true)) {
                    throw new ConflictHttpException('outlet_access_denied');
                }

                // Validate master shift belongs to outlet (if provided).
                if ($data->shiftId > 0) {
                    $masterShift = Shift::query()->whereKey($data->shiftId)->lockForUpdate()->first();

                    if ($masterShift !== null && ! $masterShift->is_active) {
                        throw new ConflictHttpException('shift_inactive');
                    }

                    if ($masterShift !== null && (int) $masterShift->outlet_id !== $outletId) {
                        throw new ConflictHttpException('shift_outlet_mismatch');
                    }
                }

                $this->outletContext->useOutlet($outlet);

                $shiftPayload = [
                    'outlet_id' => $outletId,
                    'user_id' => $userId,
                    'shift_id' => $data->shiftId,
                    'opening_balance' => $data->openingBalance,
                    'status' => CashierShift::STATUS_OPEN,
                    'started_at' => now(),
                    'notes' => $data->notes,
                ];

                return $this->cashierShiftRepository->create($shiftPayload);
            });
        } catch (Exception $e) {
            Log::error("Failed to start shift for user {$userId}: ".$e->getMessage());

            throw $e;
        }
    }

    /**
     * Blind close: the server computes the expected drawer cash, freezes the
     * Z-Report and only then reveals the variance.
     */
    public function closeShift(int $shiftSessionId, string $userId, CloseShiftData $data): ShiftCloseResult
    {
        $this->verifyUserPin($userId, $data->pinCode);

        try {
            return DB::transaction(function () use ($shiftSessionId, $userId, $data): ShiftCloseResult {
                $outletId = DB::table('cashier_shifts')->where('id', $shiftSessionId)->value('outlet_id');

                if ($outletId !== null) {
                    Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
                }

                $cashierShift = $this->cashierShiftRepository->findByIdWithLock($shiftSessionId);

                if (! $cashierShift) {
                    throw (new ModelNotFoundException)->setModel(CashierShift::class, [$shiftSessionId]);
                }

                if ($cashierShift->user_id !== $userId) {
                    throw new ShiftNotOwnedException('Unauthorized action: You cannot close a shift session that belongs to another cashier.');
                }

                // A closed shift is only reachable again through an
                // idempotent replay of the stored Z-Report.
                if ($cashierShift->status !== CashierShift::STATUS_OPEN && $cashierShift->reconciliation === null) {
                    throw new ShiftNotOpenException;
                }

                if ($cashierShift->status === CashierShift::STATUS_OPEN) {
                    ($this->paymentIntents ?? app(PaymentIntentBlockerService::class))
                        ->assertShiftCanClose((int) $cashierShift->id);
                }

                $this->assertActiveUser($userId);
                $t = now();

                return $this->persistZReport(
                    shift: $cashierShift,
                    expectedVersion: $data->expectedVersion,
                    type: CashierShiftReconciliation::TYPE_NORMAL_CLOSE,
                    closingBalance: $data->closingBalance,
                    denominationBreakdown: $data->denominationBreakdown,
                    closingNote: $data->closingNote,
                    idempotencyKey: $data->idempotencyKey,
                    evaluationTime: $t,
                    endedAt: $t,
                    closedByUserId: $userId,
                    reconciledByUserId: $userId,
                );
            });
        } catch (Exception $e) {
            Log::error("Failed to close shift session ID {$shiftSessionId}: ".$e->getMessage());

            throw $e;
        }
    }

    /**
     * Hand over an active shift to another cashier, freezing the outgoing
     * segment's expected/counted/variance snapshot.
     */
    public function handoverShift(int $shiftSessionId, string $fromUserId, HandoverShiftData $data): CashierShift
    {
        $shiftPreview = $this->getFreshActiveShift($shiftSessionId, $fromUserId);

        if ($data->toUserId === $fromUserId) {
            throw new ConflictHttpException('Cannot hand over a shift to yourself.');
        }

        $this->verifyUserPin($fromUserId, $data->pinCode);
        $this->verifyUserPin($data->toUserId, $data->toUserPin);

        try {
            return DB::transaction(function () use ($shiftSessionId, $fromUserId, $data, $shiftPreview): CashierShift {
                // Lock outlet first (total lock order: outlets -> users -> cashier_shifts).
                Outlet::query()->whereKey($shiftPreview->outlet_id)->lockForUpdate()->first();

                // Lock receiver user first (anti AB-BA with replaceUserOutlets).
                $receiverLocked = User::query()->whereKey($data->toUserId)->lockForUpdate()->first();

                $cashierShift = $this->cashierShiftRepository->findOpenShiftByIdWithLock($shiftSessionId);

                if (! $cashierShift || $cashierShift->status !== CashierShift::STATUS_OPEN || $cashierShift->user_id !== $fromUserId) {
                    throw new ShiftNotOpenException;
                }

                if ((int) $cashierShift->outlet_id !== $this->outletContext->id()) {
                    throw new ConflictHttpException('Handover failed: the shift belongs to another outlet.');
                }

                $this->assertActiveUser($fromUserId);

                $receiver = $receiverLocked ?? $this->userRepository->findById($data->toUserId);

                if (! $receiver || ! $receiver->is_active
                    || ! in_array($receiver->roleValue(), ['admin', 'manager', 'cashier'], true)) {
                    throw new ConflictHttpException('Handover failed: the receiving user is not an active POS user.');
                }

                // Outlet access: admin global; others must be assigned to this outlet.
                if (! $this->outletAccess()->hasAccess($receiver, (int) $cashierShift->outlet_id, true)) {
                    throw new ConflictHttpException('handover_user_not_in_outlet');
                }

                if ($this->getActiveShiftForUser($data->toUserId) !== null) {
                    throw new ConflictHttpException('The selected cashier already has an active shift session and cannot receive a handover.');
                }

                // One timestamp for the segment boundary and the counted snapshot.
                $t = now();
                $summary = $this->reconciliation->summarise($cashierShift, $t);
                $settings = $this->reconciliationSettings->forOutlet((int) $cashierShift->outlet_id);
                $expected = $summary->expectedBalance;
                $variance = BcMath::round(bcsub($data->amountCounted, $expected, BcMath::SCALE), BcMath::MONEY_SCALE);

                $this->reconciliation->assertDenominationMatchesIfPresent(
                    $data->denominationBreakdown,
                    $data->amountCounted,
                );

                $this->cashierShiftRepository->createHandoverRecord([
                    'cashier_shift_id' => $cashierShift->id,
                    'from_user_id' => $fromUserId,
                    'to_user_id' => $data->toUserId,
                    'amount_counted' => BcMath::round($data->amountCounted, BcMath::MONEY_SCALE),
                    'expected_at_handover' => $expected,
                    'variance_at_handover' => $variance,
                    'notes' => $data->notes,
                    'denomination_breakdown' => $data->denominationBreakdown,
                    'blind_close_applied' => (bool) $settings->blind_close_enabled,
                    'counted_at' => $t,
                ]);

                $this->cashierShiftRepository->update($cashierShift, [
                    'user_id' => $data->toUserId,
                    'version' => (int) $cashierShift->version + 1,
                ]);

                return $cashierShift->fresh();
            });
        } catch (Exception $e) {
            Log::error("Failed to handover shift session ID {$shiftSessionId}: ".$e->getMessage());

            throw $e;
        }
    }

    /**
     * Force close: either count the drawer now (Z-Report) or only cut the
     * session and leave it `pending_count` for a later reconcile.
     */
    public function forceClose(int $shiftSessionId, string $managerId, ForceCloseShiftData $data): ShiftCloseResult
    {
        try {
            return DB::transaction(function () use ($shiftSessionId, $managerId, $data): ShiftCloseResult {
                $outletId = DB::table('cashier_shifts')->where('id', $shiftSessionId)->value('outlet_id');

                if ($outletId !== null) {
                    Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
                }

                $cashierShift = $this->cashierShiftRepository->findByIdWithLock($shiftSessionId);

                if (! $cashierShift) {
                    throw (new ModelNotFoundException)->setModel(CashierShift::class, [$shiftSessionId]);
                }

                $this->assertActiveUser($managerId);

                if ($cashierShift->status !== CashierShift::STATUS_OPEN && $cashierShift->reconciliation === null) {
                    throw new ShiftNotOpenException;
                }

                $t = now();

                if ($data->closingBalance === null) {
                    if ($cashierShift->status !== CashierShift::STATUS_OPEN) {
                        throw new ShiftNotOpenException;
                    }

                    if ((int) $cashierShift->version !== $data->expectedVersion) {
                        throw ShiftVersionConflictException::make($data->expectedVersion, (int) $cashierShift->version);
                    }

                    $cashierShift->update([
                        'status' => CashierShift::STATUS_CLOSED,
                        'ended_at' => $t,
                        'reconciliation_status' => CashierShift::RECONCILIATION_PENDING_COUNT,
                        'closed_by_user_id' => $managerId,
                        'notes' => 'FORCE CLOSED BY MANAGER: '.$data->notes,
                        'version' => (int) $cashierShift->version + 1,
                    ]);

                    return new ShiftCloseResult($cashierShift->fresh(), null);
                }

                return $this->persistZReport(
                    shift: $cashierShift,
                    expectedVersion: $data->expectedVersion,
                    type: CashierShiftReconciliation::TYPE_FORCE_CLOSE_COUNTED,
                    closingBalance: $data->closingBalance,
                    denominationBreakdown: $data->denominationBreakdown,
                    closingNote: $data->notes,
                    idempotencyKey: $data->idempotencyKey,
                    evaluationTime: $t,
                    endedAt: $t,
                    closedByUserId: $managerId,
                    reconciledByUserId: $managerId,
                    shiftNotes: 'FORCE CLOSED BY MANAGER: '.$data->notes,
                );
            });
        } catch (Exception $e) {
            Log::error("Failed to force close shift session ID {$shiftSessionId}: ".$e->getMessage());

            throw $e;
        }
    }

    /**
     * Physical count for a shift cut by a force close (`pending_count`).
     */
    public function reconcile(int $shiftSessionId, string $managerId, ReconcileShiftData $data): ShiftCloseResult
    {
        try {
            return DB::transaction(function () use ($shiftSessionId, $managerId, $data): ShiftCloseResult {
                $outletId = DB::table('cashier_shifts')->where('id', $shiftSessionId)->value('outlet_id');

                if ($outletId !== null) {
                    Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
                }

                $cashierShift = $this->cashierShiftRepository->findByIdWithLock($shiftSessionId);

                if (! $cashierShift) {
                    throw (new ModelNotFoundException)->setModel(CashierShift::class, [$shiftSessionId]);
                }

                if ($cashierShift->status !== CashierShift::STATUS_CLOSED
                    || $cashierShift->reconciliation_status !== CashierShift::RECONCILIATION_PENDING_COUNT) {
                    throw ReconciliationConflictException::invalidState((string) $cashierShift->reconciliation_status);
                }

                $this->assertActiveUser($managerId);

                return $this->persistZReport(
                    shift: $cashierShift,
                    expectedVersion: $data->expectedVersion,
                    type: CashierShiftReconciliation::TYPE_FORCE_CLOSE_RECONCILED,
                    closingBalance: $data->closingBalance,
                    denominationBreakdown: $data->denominationBreakdown,
                    closingNote: $data->notes,
                    idempotencyKey: $data->idempotencyKey,
                    evaluationTime: $cashierShift->ended_at ?? now(),
                    endedAt: null,
                    closedByUserId: (string) ($cashierShift->closed_by_user_id ?? $managerId),
                    reconciledByUserId: $managerId,
                );
            });
        } catch (Exception $e) {
            Log::error("Failed to reconcile shift session ID {$shiftSessionId}: ".$e->getMessage());

            throw $e;
        }
    }

    /**
     * Write-once variance note after a blind close.
     */
    public function submitClosingNote(int $shiftSessionId, string $userId, string $note): CashierShiftReconciliationNote
    {
        $note = trim($note);

        if (mb_strlen($note) < 5 || mb_strlen($note) > 255) {
            throw ValidationException::withMessages([
                'closing_note' => ['The closing note must be between 5 and 255 characters.'],
            ]);
        }

        return DB::transaction(function () use ($shiftSessionId, $userId, $note): CashierShiftReconciliationNote {
            $cashierShift = $this->cashierShiftRepository->findByIdWithLock($shiftSessionId);

            if (! $cashierShift) {
                throw (new ModelNotFoundException)->setModel(CashierShift::class, [$shiftSessionId]);
            }

            $this->assertActiveUser($userId);

            $reconciliation = CashierShiftReconciliation::query()
                ->where('cashier_shift_id', $cashierShift->id)
                ->lockForUpdate()
                ->first();

            if (! $reconciliation) {
                throw ReconciliationConflictException::required();
            }

            if (CashierShiftReconciliationNote::query()
                ->where('cashier_shift_reconciliation_id', $reconciliation->id)
                ->exists()) {
                throw ReconciliationConflictException::noteAlreadySubmitted();
            }

            return CashierShiftReconciliationNote::query()->create([
                'cashier_shift_reconciliation_id' => $reconciliation->id,
                'note' => $note,
                'submitted_by_user_id' => $userId,
                'submitted_at' => now(),
            ]);
        });
    }

    /**
     * Shared Z-Report writer for close, counted force-close and reconcile.
     */
    private function persistZReport(
        CashierShift $shift,
        int $expectedVersion,
        string $type,
        string $closingBalance,
        ?array $denominationBreakdown,
        ?string $closingNote,
        ?string $idempotencyKey,
        CarbonInterface $evaluationTime,
        ?CarbonInterface $endedAt,
        string $closedByUserId,
        string $reconciledByUserId,
        ?string $shiftNotes = null,
    ): ShiftCloseResult {
        $closingBalance = BcMath::round($closingBalance, BcMath::MONEY_SCALE);
        $closingNote = $closingNote !== null ? trim($closingNote) : null;

        if ($closingNote !== null && $closingNote !== '' && (mb_strlen($closingNote) < 5 || mb_strlen($closingNote) > 255)) {
            throw ValidationException::withMessages([
                'closing_note' => ['The closing note must be between 5 and 255 characters.'],
            ]);
        }

        $fingerprint = RequestFingerprint::make([
            'shift_id' => (int) $shift->id,
            'type' => $type,
            'closing_balance' => $closingBalance,
            'denomination_breakdown' => $denominationBreakdown,
            'closing_note' => $closingNote,
            'closed_by_user_id' => $closedByUserId,
            'reconciled_by_user_id' => $reconciledByUserId,
        ]);

        $existing = CashierShiftReconciliation::query()
            ->where('cashier_shift_id', $shift->id)
            ->first();

        if ($existing !== null) {
            if ($idempotencyKey !== null
                && (string) $existing->idempotency_key === $idempotencyKey
                && hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                return new ShiftCloseResult($shift->fresh(), $existing, replayed: true);
            }

            if ($idempotencyKey !== null && (string) $existing->idempotency_key === $idempotencyKey) {
                throw IdempotencyConflictException::keyReused();
            }

            throw new ShiftNotOpenException;
        }

        if ((int) $shift->version !== $expectedVersion) {
            throw ShiftVersionConflictException::make($expectedVersion, (int) $shift->version);
        }

        $this->reconciliation->assertDenominationMatchesIfPresent($denominationBreakdown, $closingBalance);

        $summary = $this->reconciliation->summarise($shift, $evaluationTime);
        $variance = BcMath::round(bcsub($closingBalance, $summary->expectedBalance, BcMath::SCALE), BcMath::MONEY_SCALE);
        $settings = $this->reconciliationSettings->forOutlet((int) $shift->outlet_id);
        $requiresVarianceNote = $this->reconciliation->requiresVarianceNote(
            $variance,
            (string) $settings->variance_note_threshold,
        );
        $reconciledAt = now();

        $reconciliation = CashierShiftReconciliation::query()->create([
            ...$summary->toReconciliationAttributes(),
            'channel_breakdown_snapshot' => $summary->channelBreakdown,
            'cashier_shift_id' => $shift->id,
            'outlet_id' => $shift->outlet_id,
            'reconciliation_type' => $type,
            'closing_balance' => $closingBalance,
            'variance' => $variance,
            'handover_segments_snapshot' => $this->reconciliation->handoverSegments($shift, $evaluationTime, $closingBalance),
            'denomination_breakdown' => $denominationBreakdown,
            'blind_close_applied' => $type === CashierShiftReconciliation::TYPE_NORMAL_CLOSE
                && (bool) $settings->blind_close_enabled,
            'requires_variance_note' => $requiresVarianceNote,
            'closed_by_user_id' => $closedByUserId,
            'reconciled_by_user_id' => $reconciledByUserId,
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
            'shift_ended_at' => $endedAt ?? $evaluationTime,
            'reconciled_at' => $reconciledAt,
        ]);

        $shiftPayload = [
            'closing_balance' => $closingBalance,
            'expected_balance' => $summary->expectedBalance,
            'variance' => $variance,
            'reconciliation_status' => CashierShift::RECONCILIATION_RECONCILED,
            'version' => (int) $shift->version + 1,
        ];

        if ($endedAt !== null) {
            $shiftPayload['status'] = CashierShift::STATUS_CLOSED;
            $shiftPayload['ended_at'] = $endedAt;
            $shiftPayload['closed_by_user_id'] = $closedByUserId;
        }

        if ($shiftNotes !== null) {
            $shiftPayload['notes'] = $shiftNotes;
        }

        $shift->update($shiftPayload);

        if ($closingNote !== null && $closingNote !== '') {
            CashierShiftReconciliationNote::query()->create([
                'cashier_shift_reconciliation_id' => $reconciliation->id,
                'note' => $closingNote,
                'submitted_by_user_id' => $reconciledByUserId,
                'submitted_at' => $reconciledAt,
            ]);
        }

        return new ShiftCloseResult($shift->fresh(), $reconciliation);
    }

    /**
     * @throws ModelNotFoundException|ShiftNotOwnedException
     */
    protected function getFreshActiveShift(int $shiftSessionId, string $userId): CashierShift
    {
        $cashierShift = $this->cashierShiftRepository->findOpenShiftById($shiftSessionId);

        if (! $cashierShift) {
            throw new ModelNotFoundException("Active shift session with ID {$shiftSessionId} not found or already closed.");
        }

        if ($cashierShift->user_id !== $userId) {
            throw new ShiftNotOwnedException('Unauthorized action: You cannot close a shift session that belongs to another cashier.');
        }

        return $cashierShift;
    }

    /**
     * @throws AuthorizationException
     */
    protected function verifyUserPin(string $userId, #[SensitiveParameter] string $pinCode): void
    {
        $user = $this->userRepository->findById($userId);

        if (! $user || ! Hash::check($pinCode, $user->pin_code)) {
            throw new AuthorizationException('Invalid PIN code. Access denied.');
        }
    }

    /**
     * Cheap re-check after the shift lock: the user may have been deactivated
     * while this request was waiting.
     */
    protected function assertActiveUser(string $userId): void
    {
        $user = $this->userRepository->findById($userId);

        if (! $user || ! $user->is_active) {
            throw new AuthorizationException('Your account is no longer active. Contact a manager.');
        }
    }
}
