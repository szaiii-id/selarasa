<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Shift;

use App\DTOs\ForceCloseShiftData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\ForceCloseShiftRequest;
use App\Http\Requests\Shift\IndexCashierShiftRequest;
use App\Http\Resources\CashierShiftResource;
use App\Services\CashierShiftService;
use Illuminate\Auth\Access\AuthorizationException;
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
    public function index(IndexCashierShiftRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $shifts = $this->cashierShiftService->getPaginatedHistory(
            (int) ($validated['per_page'] ?? 15),
            $filters
        );

        return CashierShiftResource::collection($shifts);
    }

    /**
     * @throws AuthorizationException
     */
    public function forceClose(ForceCloseShiftRequest $request, int $id): JsonResponse
    {
        // ForceCloseShiftRequest already authorized 'forceClose' for the resolved shift.
        $shift = $this->cashierShiftService->forceClose($id, (string) Auth::id(), ForceCloseShiftData::fromArray($request->validated()));

        return response()->json([
            'message' => 'Shift has been forcefully closed by manager.',
            'data' => CashierShiftResource::make($shift),
        ], Response::HTTP_OK);
    }
}
