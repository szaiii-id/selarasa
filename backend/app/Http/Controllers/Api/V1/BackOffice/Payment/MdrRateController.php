<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\ClosePaymentMdrRateRequest;
use App\Http\Requests\Payment\StorePaymentMdrRateRequest;
use App\Http\Resources\PaymentMdrRateResource;
use App\Models\PaymentMdrRate;
use App\Services\Payment\PaymentMdrRateService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MdrRateController extends Controller
{
    public function __construct(
        private readonly PaymentMdrRateService $rates,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PaymentMdrRate::class);
        $paginator = $this->rates->paginateForOutlet(
            $this->outletContext->id(),
            $request->query(),
            (int) $request->query('per_page', 50),
        );

        return response()->json([
            'data' => PaymentMdrRateResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(StorePaymentMdrRateRequest $request): JsonResponse
    {
        $this->authorize('create', PaymentMdrRate::class);
        $rate = $this->rates->create(
            $request->validated(),
            $this->outletContext->id(),
            $request->user(),
        );

        return response()->json([
            'message' => 'MDR rate created.',
            'data' => new PaymentMdrRateResource($rate),
        ], 201);
    }

    public function update(ClosePaymentMdrRateRequest $request, int $id): JsonResponse
    {
        $rate = $this->rates->findForOutlet($id, $this->outletContext->id());
        $this->authorize('update', $rate);
        $updated = $this->rates->update($rate, $request->validated(), $this->outletContext->id());

        return response()->json([
            'message' => 'MDR rate updated.',
            'data' => new PaymentMdrRateResource($updated),
        ]);
    }

    public function close(ClosePaymentMdrRateRequest $request, int $id): JsonResponse
    {
        $rate = $this->rates->findForOutlet($id, $this->outletContext->id());
        $this->authorize('update', $rate);
        $closed = $this->rates->close($rate, (string) $request->validated('effective_to'), $this->outletContext->id());

        return response()->json([
            'message' => 'MDR rate closed.',
            'data' => new PaymentMdrRateResource($closed),
        ]);
    }
}
