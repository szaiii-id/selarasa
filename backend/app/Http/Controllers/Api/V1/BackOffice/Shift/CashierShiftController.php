<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Shift;

use App\DTOs\ForceCloseShiftData;
use App\DTOs\ReconcileShiftData;
use App\DTOs\ShiftCashMovementData;
use App\DTOs\ShiftCloseResult;
use App\Exceptions\ReconciliationConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\CashMovementRequest;
use App\Http\Requests\Shift\ClosingNoteRequest;
use App\Http\Requests\Shift\ForceCloseShiftRequest;
use App\Http\Requests\Shift\IndexCashierShiftRequest;
use App\Http\Requests\Shift\ReconcileShiftRequest;
use App\Http\Requests\Shift\UpdateReconciliationSettingRequest;
use App\Http\Resources\CashierShiftCashMovementResource;
use App\Http\Resources\CashierShiftResource;
use App\Http\Resources\OutletReconciliationSettingResource;
use App\Http\Resources\ShiftReconciliationResource;
use App\Http\Resources\XReportResource;
use App\Models\CashierShift;
use App\Models\PaymentIntent;
use App\Services\CashierShiftService;
use App\Services\Shift\CashMovementService;
use App\Services\Shift\ShiftReconciliationService;
use App\Services\Shift\ShiftReconciliationSettingService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CashierShiftController extends Controller
{
    public function __construct(
        protected CashierShiftService $cashierShiftService,
        private readonly ShiftReconciliationService $reconciliation,
        private readonly ShiftReconciliationSettingService $settingsService,
        private readonly CashMovementService $cashMovements,
        private readonly OutletContext $outletContext,
    ) {}

    private function assertOutlet(CashierShift $shift): void
    {
        if ((int) $shift->outlet_id !== $this->outletContext->id()) {
            abort(404);
        }
    }

    public function index(IndexCashierShiftRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $filters['outlet_id'] = $this->outletContext->id();

        return CashierShiftResource::collection(
            $this->cashierShiftService->getPaginatedHistory((int) ($validated['per_page'] ?? 15), $filters)
        );
    }

    /**
     * Two-stage force close: counted now (Z-Report) or session cut only.
     */
    public function forceClose(ForceCloseShiftRequest $request, int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
        $result = $this->cashierShiftService->forceClose(
            $id,
            (string) Auth::id(),
            ForceCloseShiftData::fromArray($request->validated()),
        );

        $pendingPaymentIntents = PaymentIntent::query()
            ->where('cashier_shift_id', $id)
            ->where('status', PaymentIntent::STATUS_PENDING)
            ->orderBy('id')
            ->get()
            ->map(static fn (PaymentIntent $intent): array => [
                'uuid' => $intent->uuid,
                'status' => $intent->status,
                'amount' => $intent->amount,
                'merchant_order_id' => $intent->merchant_order_id,
                'expires_at' => $intent->expires_at->toIso8601String(),
            ])
            ->all();

        return $this->closeResponse($result, 'Shift has been forcefully closed by manager.', $pendingPaymentIntents);
    }

    /**
     * Physical count for a pending_count shift.
     */
    public function reconcile(ReconcileShiftRequest $request, int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
        $this->authorize('reconcile', $shift);

        $result = $this->cashierShiftService->reconcile(
            $id,
            (string) Auth::id(),
            ReconcileShiftData::fromArray($request->validated()),
        );

        return $this->closeResponse($result, 'Shift reconciled successfully.');
    }

    public function cashMovements(int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
        $this->authorize('recordCashMovement', $shift);

        return response()->json([
            'data' => CashierShiftCashMovementResource::collection($this->cashMovements->listForShift($shift)),
        ]);
    }

    public function storeCashMovement(CashMovementRequest $request, int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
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

    public function xReport(int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
        $this->authorize('viewXReport', $shift);

        return response()->json(['data' => new XReportResource($this->reconciliation->xReport($shift))]);
    }

    public function zReport(int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
        $this->authorize('viewZReport', $shift);

        $reconciliation = $shift->reconciliation;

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

    public function closingNote(ClosingNoteRequest $request, int $id): JsonResponse
    {
        $shift = $this->cashierShiftService->findShift($id);
        $this->assertOutlet($shift);
        $this->authorize('closingNote', $shift);

        $note = $this->cashierShiftService->submitClosingNote(
            $id,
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

    public function showSettings(): JsonResponse
    {
        $this->authorize('viewSettings', CashierShift::class);

        return response()->json([
            'data' => new OutletReconciliationSettingResource(
                $this->settingsService->forOutlet($this->outletContext->id())
            ),
        ]);
    }

    public function updateSettings(UpdateReconciliationSettingRequest $request): JsonResponse
    {
        $this->authorize('updateSettings', CashierShift::class);

        $setting = $this->settingsService->update(
            $this->outletContext->id(),
            (int) $request->validated('expected_version'),
            $request->validated(),
            $request->user(),
        );

        return response()->json([
            'message' => 'Reconciliation settings updated.',
            'data' => new OutletReconciliationSettingResource($setting),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>|null  $pendingPaymentIntents
     */
    private function closeResponse(
        ShiftCloseResult $result,
        string $message,
        ?array $pendingPaymentIntents = null,
    ): JsonResponse {
        $reconciliation = $result->reconciliation;

        if ($reconciliation !== null) {
            $reconciliation->load('note');
            $reconciliation->setAttribute(
                'postCloseVoids',
                $this->reconciliation->postCloseVoids($reconciliation)->toArray(),
            );
        }

        $payload = [
            'message' => $message,
            'data' => $reconciliation !== null
                ? new ShiftReconciliationResource($reconciliation)
                : new CashierShiftResource($result->shift),
            'shift' => new CashierShiftResource($result->shift),
            'pending_payment_intents' => $pendingPaymentIntents ?? [],
        ];

        $response = response()->json($payload, Response::HTTP_OK);

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }
}
