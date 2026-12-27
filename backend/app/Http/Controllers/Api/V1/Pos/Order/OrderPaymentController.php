<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Order;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Exceptions\NoOpenShiftException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\CancelOrderPaymentSessionRequest;
use App\Http\Requests\Order\StoreOrderPaymentRequest;
use App\Http\Resources\OrderPaymentResource;
use App\Http\Resources\OrderPosResource;
use App\Http\Resources\PaymentIntentPosResource;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\Payment\MixedPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * POS mixed-split payment legs and partially paid order recovery
 * (PRD-SR-PAY-002 §8).
 */
class OrderPaymentController extends Controller
{
    public function __construct(
        private readonly MixedPaymentService $mixedPayments,
        private readonly CashierShiftRepositoryInterface $cashierShifts,
    ) {}

    public function partiallyPaid(Request $request): JsonResponse
    {
        $orders = $this->mixedPayments->partiallyPaidForShift($this->activeShift($request->user()));

        return response()->json([
            'data' => $orders
                ->map(fn ($order): array => (new OrderPosResource($order))->toArray($request))
                ->all(),
            'meta' => ['total' => $orders->count()],
        ]);
    }

    public function store(StoreOrderPaymentRequest $request, int $order): JsonResponse
    {
        $result = $this->mixedPayments->addPayment(
            $this->activeShift($request->user()),
            $order,
            $request->validated(),
            (string) $request->validated('idempotency_key'),
            $request->user(),
        );

        $orderModel = $result['order'];

        $response = response()->json([
            'data' => [
                'order' => (new OrderPosResource($orderModel))->toArray($request),
                'payments' => $result['payments']
                    ->map(fn ($payment): array => (new OrderPaymentResource($payment))->toArray($request))
                    ->values()
                    ->all(),
                'active_payment_intent' => $result['active_payment_intent'] !== null
                    ? (new PaymentIntentPosResource($result['active_payment_intent']))->toArray($request)
                    : null,
                'open_drawer' => (bool) $result['open_drawer'],
            ],
        ], Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function cancelSession(CancelOrderPaymentSessionRequest $request, int $order): JsonResponse
    {
        $result = $this->mixedPayments->cancelSession(
            $this->activeShift($request->user()),
            $order,
            $request->validated(),
            $request->user(),
        );

        return response()->json([
            'data' => (new OrderPosResource($result['order']))->toArray($request),
            'voided_payment_ids' => $result['voided_payment_ids'],
        ]);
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
