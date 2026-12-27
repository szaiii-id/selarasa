<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\StorePaymentRefundRequest;
use App\Http\Resources\PaymentRefundResource;
use App\Models\Order;
use App\Services\Payment\PaymentRefundService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Order-scoped refund entry point supporting per-leg allocations
 * (PRD-SR-PAY-002 §4.4, §8).
 */
class OrderRefundController extends Controller
{
    public function __construct(
        private readonly PaymentRefundService $refunds,
        private readonly OutletContext $outletContext,
    ) {}

    public function store(StorePaymentRefundRequest $request, int $order): JsonResponse
    {
        $orderModel = Order::query()
            ->where('outlet_id', $this->outletContext->id())
            ->find($order);

        if (! $orderModel instanceof Order) {
            abort(404, 'order_not_found');
        }

        $result = $this->refunds->createForOrder(
            $this->outletContext->id(),
            (int) $orderModel->id,
            $request->validated(),
            (string) $request->validated('idempotency_key'),
            $request->user(),
        );

        $resources = array_map(
            static fn ($refund): array => (new PaymentRefundResource($refund))->toArray($request),
            $result['refunds'],
        );

        $response = response()->json([
            'data' => $resources[0] ?? null,
            'refunds' => $resources,
        ], Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }
}
