<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\ResolveManualRefundRequest;
use App\Http\Resources\PaymentRefundResource;
use App\Services\Payment\PaymentRefundService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;

class PaymentRefundController extends Controller
{
    public function __construct(
        private readonly PaymentRefundService $refunds,
        private readonly OutletContext $outletContext,
    ) {}

    public function resolveManual(ResolveManualRefundRequest $request, string $uuid): JsonResponse
    {
        $refund = $this->refunds->resolveManual(
            $this->outletContext->id(),
            $uuid,
            $request->validated(),
            $request->user(),
        );

        return response()->json([
            'message' => 'Manual refund resolved.',
            'data' => new PaymentRefundResource($refund),
        ]);
    }
}
