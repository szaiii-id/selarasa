<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderBackOfficeResource;
use App\Models\Order;
use App\Services\Order\OrderCompletionService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RemoteOrderRecoveryController extends Controller
{
    public function __construct(
        private readonly OrderCompletionService $completion,
        private readonly OutletContext $outletContext,
    ) {}

    public function retryStock(Request $request, int $order): JsonResponse
    {
        $model = $this->findOrder($order);
        $this->completion->retryRemoteStockDeduction($model, $model->outlet, $request->user());

        return response()->json([
            'message' => 'Remote stock deduction reconciled.',
            'data' => new OrderBackOfficeResource($this->loadOrder($model->id)),
        ]);
    }

    public function releaseKds(Request $request, int $order): JsonResponse
    {
        $model = $this->findOrder($order);
        $this->completion->releaseRemoteKds($model, $request->user());

        return response()->json([
            'message' => 'Remote KDS released.',
            'data' => new OrderBackOfficeResource($this->loadOrder($model->id)),
        ]);
    }

    private function findOrder(int $orderId): Order
    {
        $order = Order::query()
            ->where('outlet_id', $this->outletContext->id())
            ->whereKey($orderId)
            ->first();

        if (! $order instanceof Order) {
            abort(404, 'order_not_found');
        }

        if (! $order->is_remote_order) {
            abort(409, 'order_not_remote');
        }

        return $order;
    }

    private function loadOrder(int $orderId): Order
    {
        return Order::query()
            ->with(['items.modifiers', 'payments', 'salesChannel', 'cashier', 'outlet', 'cashierShift.shift'])
            ->findOrFail($orderId);
    }
}
