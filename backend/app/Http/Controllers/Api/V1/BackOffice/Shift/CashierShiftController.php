<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Shift;

use App\DTOs\ForceCloseShiftData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\ForceCloseShiftRequest;
use App\Http\Resources\CashierShiftResource;
use App\Models\CashierShift;
use App\Services\CashierShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CashierShiftController extends Controller
{
    public function __construct(
        protected CashierShiftService $cashierShiftService
    ) {}

    /**
     * Display paginated shift history for auditing (Back Office view).
     */
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CashierShift::class);

        $shifts = $this->cashierShiftService->getPaginatedHistory(
            max(1, min((int) request()->query('per_page', 15), 100)),
            request()->except(['page', 'per_page'])
        );

        return CashierShiftResource::collection($shifts);
    }

    public function forceClose(ForceCloseShiftRequest $request, int $id): JsonResponse
    {
        $shiftModel = CashierShift::query()->find($id);
        if ($shiftModel) {
            $this->authorize('forceClose', $shiftModel);
        }

        $shift = $this->cashierShiftService->forceClose($id, Auth::id(), ForceCloseShiftData::fromArray($request->validated()));

        return response()->json([
            'message' => 'Shift has been forcefully closed by manager.',
            'data' => CashierShiftResource::make($shift),
        ], Response::HTTP_OK);
    }
}
