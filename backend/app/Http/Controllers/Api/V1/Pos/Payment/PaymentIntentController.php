<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Payment;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\DTOs\Payment\CreatePaymentIntentData;
use App\Exceptions\NoOpenShiftException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\StorePaymentIntentRequest;
use App\Http\Resources\PaymentIntentPosResource;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\Payment\PaymentIntentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * POS dynamic QRIS payment intent endpoints (PRD-SR-PAY-003 §10.1).
 */
class PaymentIntentController extends Controller
{
    public function __construct(
        private readonly PaymentIntentService $intents,
        private readonly CashierShiftRepositoryInterface $cashierShifts,
    ) {}

    public function store(StorePaymentIntentRequest $request): JsonResponse
    {
        $user = $request->user();
        $shift = $this->activeShift($user);

        $result = $this->intents->create(
            $shift,
            CreatePaymentIntentData::fromArray($request->validated()),
            (string) $request->validated('idempotency_key'),
            $user,
        );

        $response = response()->json(
            ['data' => new PaymentIntentPosResource($result->intent)],
            Response::HTTP_CREATED,
        );

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $intent = $this->intents->show($this->activeShift($user), $uuid);

        return response()->json(['data' => new PaymentIntentPosResource($intent)]);
    }

    public function refresh(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $intent = $this->intents->refresh($this->activeShift($user), $uuid, $user);

        return response()->json(['data' => new PaymentIntentPosResource($intent)]);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $intent = $this->intents->cancel($this->activeShift($user), $uuid, $user);

        return response()->json(['data' => new PaymentIntentPosResource($intent)]);
    }

    private function activeShift(User $user): CashierShift
    {
        $shift = $this->cashierShifts->findOpenShiftByUser((string) $user->id);

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        return $shift;
    }
}
