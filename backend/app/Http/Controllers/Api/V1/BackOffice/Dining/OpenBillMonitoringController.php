<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Dining;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dining\IndexOpenBillEventRequest;
use App\Http\Resources\OpenBillResource;
use App\Models\OpenBill;
use App\Services\Dining\OpenBillService;
use App\Support\IdempotencyKey;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpenBillMonitoringController extends Controller
{
    public function __construct(
        private readonly OpenBillService $openBills,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->openBills->paginateOpen(
            $this->outletContext->id(),
            $request->query(),
            (int) $request->query('per_page', 15),
        );

        return response()->json([
            'data' => OpenBillResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json([
            'data' => new OpenBillResource($this->openBills->find($id, $this->outletContext->id())),
        ]);
    }

    public function events(IndexOpenBillEventRequest $request): JsonResponse
    {
        $paginator = $this->openBills->paginateEvents(
            $this->outletContext->id(),
            $request->query(),
            (int) $request->query('per_page', 15),
        );

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function forceCancel(Request $request, int $id): JsonResponse
    {
        $bill = OpenBill::query()->where('outlet_id', $this->outletContext->id())->findOrFail($id);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $cancelled = $this->openBills->forceCancel(
            $bill,
            (int) $data['expected_version'],
            (string) $data['reason'],
            $key,
            $request->user(),
        );

        return response()->json(['data' => new OpenBillResource($cancelled)]);
    }
}
