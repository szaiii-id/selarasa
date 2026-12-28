<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PublicSelfOrder;

use App\Http\Controllers\Controller;
use App\Http\Requests\SelfOrder\QuoteSelfOrderRequest;
use App\Http\Requests\SelfOrder\SubmitSelfOrderRequest;
use App\Services\SelfOrder\SelfOrderService;
use App\Services\SelfOrder\TableQrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public table QR self-order surface. Token possession grants only the menu,
 * request creation, and status/cancel for requests made with that QR token.
 */
class PublicSelfOrderController extends Controller
{
    public function __construct(
        private readonly TableQrService $tableQr,
        private readonly SelfOrderService $selfOrders,
    ) {}

    public function show(string $token): JsonResponse
    {
        $qr = $this->tableQr->findActiveByToken($token);

        return response()->json(['data' => $this->selfOrders->info($qr)]);
    }

    public function menu(string $token): JsonResponse
    {
        $qr = $this->tableQr->findActiveByToken($token);

        return response()->json(['data' => $this->selfOrders->menu($qr)]);
    }

    public function quote(QuoteSelfOrderRequest $request, string $token): JsonResponse
    {
        $qr = $this->tableQr->findActiveByToken($token);

        return response()->json(['data' => $this->selfOrders->quote($qr, $request->validated())]);
    }

    public function submit(SubmitSelfOrderRequest $request, string $token): JsonResponse
    {
        $qr = $this->tableQr->findActiveByToken($token);
        $result = $this->selfOrders->submit(
            $qr,
            $request->validated(),
            (string) $request->header('Idempotency-Key', ''),
        );

        return response()->json([
            'data' => [
                'request' => $this->selfOrders->serialize($result['request']),
                'tracking_token' => $result['tracking_token'],
                'replayed' => $result['replayed'],
            ],
        ], $result['replayed'] ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    public function status(Request $request, string $token, string $trackingToken): JsonResponse
    {
        $qr = $this->tableQr->findActiveByToken($token);

        return response()->json(['data' => $this->selfOrders->status($trackingToken, (int) $qr->id)]);
    }

    public function cancel(Request $request, string $token, string $trackingToken): JsonResponse
    {
        $qr = $this->tableQr->findActiveByToken($token);

        return response()->json(['data' => $this->selfOrders->cancel($trackingToken, (int) $qr->id)]);
    }
}
