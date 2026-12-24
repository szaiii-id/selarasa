<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Shift;

use App\DTOs\CloseShiftData;
use App\DTOs\HandoverShiftData;
use App\DTOs\ShiftCashMovementData;
use App\DTOs\StartShiftData;
use App\Exceptions\NoOpenShiftException;
use App\Exceptions\ReconciliationConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\CashMovementRequest;
use App\Http\Requests\Shift\CloseShiftRequest;
use App\Http\Requests\Shift\ClosingNoteRequest;
use App\Http\Requests\Shift\HandoverShiftRequest;
use App\Http\Requests\Shift\ReverseCashMovementRequest;
use App\Http\Requests\Shift\StartShiftRequest;
use App\Http\Requests\Shift\XReportRequest;
use App\Http\Resources\CashierShiftCashMovementResource;
use App\Http\Resources\CashierShiftResource;
use App\Http\Resources\PosBlindShiftResource;
use App\Http\Resources\ShiftReconciliationResource;
use App\Http\Resources\XReportResource;
use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Services\CashierShiftService;
use App\Services\Shift\CashMovementService;
use App\Services\Shift\ShiftReconciliationService;
use App\Services\Shift\ShiftReconciliationSettingService;
use App\Services\Shift\SupervisorPinVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CashierShiftController extends Controller
{
    public function __construct(
        protected CashierShiftService $cashierShiftService,
        private readonly ShiftReconciliationService $reconciliation,
        private readonly ShiftReconciliationSettingService $settings,
        private readonly CashMovementService $cashMovements,
        private readonly SupervisorPinVerifier $supervisorPins,
    ) {}

    /**
     * Current shift of the logged-in user. While open and blind close is on,
     * the response is an allow-list without any expected-cash figure.
     */
    public function current(): JsonResponse
    {
        $this->authorize('viewCurrent', CashierShift::class);

        $shift = $this->cashierShiftService->getActiveShiftForUser((string) Auth::id());

        if (! $shift) {
            return response()->json([
                'message' => 'No active shift session found.',
                'data' => null,
            ], Response::HTTP_OK);
        }

        $settings = $this->settings->forOutlet((int) $shift->outlet_id);
        $blind = $shift->status === CashierShift::STATUS_OPEN && (bool) $settings->blind_close_enabled;

        $data = $blind
            ? new PosBlindShiftResource($shift->load(['user', 'shift']))
            : new CashierShiftResource($shift->load(['user', 'shift', 'handovers', 'reconciliation.note']));

        return response()->json([
            'message' => 'Active shift session retrieved successfully.',
            'data' => $data,
            'reconciliation_policy' => [
                'cash_out_approval_threshold' => (string) $settings->cash_out_approval_threshold,
                'blind_close_enabled' => (bool) $settings->blind_close_enabled,
                'enforce_cash_out_balance_guard' => (bool) $settings->enforce_cash_out_balance_guard,
            ],
        ], Response::HTTP_OK);
    }

    public function start(StartShiftRequest $request): JsonResponse
    {
        $this->authorize('start', CashierShift::class);

        $shift = $this->cashierShiftService->startShift(
            (string) Auth::id(),
            StartShiftData::fromArray($request->validated()),
        );

        return response()->json([
            'message' => 'Shift session started successfully.',
            'data' => new CashierShiftResource($shift),
        ], Response::HTTP_CREATED);
    }

    /**
     * Blind close: the server computes expected cash and freezes the Z-Report.
     */
    public function close(CloseShiftRequest $request, int $id): JsonResponse
    {
        $shiftModel = CashierShift::query()->find($id);

        if ($shiftModel) {
            $this->authorize('close', $shiftModel);
        }

        $result = $this->cashierShiftService->closeShift(
            $id,
            (string) Auth::id(),
            CloseShiftData::fromArray($request->validated()),
        );

        $reconciliation = $result->reconciliation;

        if ($reconciliation !== null) {
            $reconciliation->load('note');
            $reconciliation->setAttribute(
                'postCloseVoids',
                $this->reconciliation->postCloseVoids($reconciliation)->toArray(),
            );
        }

        $response = response()->json([
            'message' => 'Shift session closed successfully.',
            'data' => $reconciliation !== null
                ? new ShiftReconciliationResource($reconciliation)
                : new CashierShiftResource($result->shift),
            'shift' => new CashierShiftResource($result->shift),
        ], Response::HTTP_OK);

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function handover(HandoverShiftRequest $request, int $id): JsonResponse
    {
        $shiftModel = CashierShift::query()->find($id);

        if ($shiftModel) {
            $this->authorize('handover', $shiftModel);
        }

        $shift = $this->cashierShiftService->handoverShift(
            $id,
            (string) Auth::id(),
            HandoverShiftData::fromArray($request->validated()),
        );

        $settings = $this->settings->forOutlet((int) $shift->outlet_id);
        $blind = $shift->status === CashierShift::STATUS_OPEN
            && (bool) $settings->blind_close_enabled
            && $request->user()?->roleValue() === 'cashier';

        if ($blind) {
            // The outgoing cashier must not learn the expected amount or the
            // variance of their segment.
            return response()->json([
                'message' => 'Serah terima tercatat.',
                'data' => new PosBlindShiftResource($shift->load(['user', 'shift'])),
            ], Response::HTTP_OK);
        }

        return response()->json([
            'message' => 'Shift session handed over successfully.',
            'data' => new CashierShiftResource($shift->load(['user', 'shift', 'handovers'])),
        ], Response::HTTP_OK);
    }

    public function cashMovements(): JsonResponse
    {
        $shift = $this->activeShift();
        $this->authorize('recordCashMovement', $shift);

        return response()->json([
            'data' => CashierShiftCashMovementResource::collection($this->cashMovements->listForShift($shift)),
        ]);
    }

    public function storeCashMovement(CashMovementRequest $request): JsonResponse
    {
        $shift = $this->activeShift();
        $this->authorize('recordCashMovement', $shift);

        $movement = $this->cashMovements->record(
            $shift,
            ShiftCashMovementData::fromArray($request->validated()),
            $request->user(),
            (string) $request->validated('idempotency_key'),
        );

        return response()->json([
            'message' => 'Cash movement recorded.',
            'data' => new CashierShiftCashMovementResource($movement->load(['createdBy', 'approvedBy'])),
        ], Response::HTTP_CREATED);
    }

    public function reverseCashMovement(ReverseCashMovementRequest $request, int $movement): JsonResponse
    {
        $original = CashierShiftCashMovement::query()->with('cashierShift')->findOrFail($movement);

        if ($original->cashierShift !== null) {
            $this->authorize('recordCashMovement', $original->cashierShift);
        }

        $reversal = $this->cashMovements->reverse(
            $movement,
            (string) $request->validated('reason'),
            (string) $request->validated('idempotency_key'),
            $request->user(),
            $request->validated('approval_username'),
            $request->validated('approval_pin'),
        );

        return response()->json([
            'message' => 'Cash movement reversed.',
            'data' => new CashierShiftCashMovementResource($reversal->load(['createdBy', 'approvedBy'])),
        ], Response::HTTP_CREATED);
    }

    public function xReport(XReportRequest $request): JsonResponse
    {
        $shift = $this->activeShift();
        $this->authorize('viewXReport', $shift);

        if ($request->user()?->roleValue() === 'cashier') {
            $this->supervisorPins->verify(
                $request->validated('approval_username'),
                $request->validated('approval_pin'),
                (int) $shift->outlet_id,
            );
        }

        return response()->json(['data' => new XReportResource($this->reconciliation->xReport($shift))]);
    }

    public function zReport(int $shift): JsonResponse
    {
        $model = $this->cashierShiftService->findShift($shift);
        $this->authorize('viewZReport', $model);

        $reconciliation = $model->reconciliation;

        if ($reconciliation === null) {
            throw ReconciliationConflictException::required();
        }

        $reconciliation->load('note');
        $reconciliation->setAttribute(
            'postCloseVoids',
            $this->reconciliation->postCloseVoids($reconciliation)->toArray(),
        );

        return response()->json(['data' => new ShiftReconciliationResource($reconciliation)]);
    }

    public function closingNote(ClosingNoteRequest $request, int $shift): JsonResponse
    {
        $model = $this->cashierShiftService->findShift($shift);
        $this->authorize('closingNote', $model);

        $note = $this->cashierShiftService->submitClosingNote(
            $shift,
            (string) Auth::id(),
            (string) $request->validated('closing_note'),
        );

        return response()->json([
            'message' => 'Closing note submitted.',
            'data' => [
                'id' => $note->id,
                'note' => $note->note,
                'submitted_by_user_id' => $note->submitted_by_user_id,
                'submitted_at' => $note->submitted_at->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    private function activeShift(): CashierShift
    {
        $shift = $this->cashierShiftService->getActiveShiftForUser((string) Auth::id());

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        return $shift;
    }
}
