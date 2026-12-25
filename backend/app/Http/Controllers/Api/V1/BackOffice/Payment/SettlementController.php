<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\ImportPaymentSettlementRequest;
use App\Http\Resources\PaymentSettlementBatchResource;
use App\Models\PaymentSettlementBatch;
use App\Services\Payment\PaymentSettlementImportService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function __construct(
        private readonly PaymentSettlementImportService $imports,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $paginator = PaymentSettlementBatch::query()
            ->with(['lines' => fn ($q) => $q->orderBy('id')])
            ->where(function ($query) use ($outletId): void {
                $query->whereNull('outlet_id')->orWhere('outlet_id', $outletId);
            })
            ->when($request->query('provider'), fn ($q, $provider) => $q->where('provider', (string) $provider))
            ->orderByDesc('settlement_date')
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 50));

        return response()->json([
            'data' => PaymentSettlementBatchResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(ImportPaymentSettlementRequest $request): JsonResponse
    {
        $result = $this->imports->import(
            $request->file('file'),
            (string) $request->validated('provider'),
            (string) $request->validated('settlement_date'),
            $this->outletContext->id(),
            $request->user(),
        );

        return response()->json([
            'message' => 'Settlement CSV imported.',
            'data' => new PaymentSettlementBatchResource($result['batch']),
        ], 201);
    }
}
