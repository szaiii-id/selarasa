<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Shift;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\StoreShiftRequest;
use App\Http\Requests\Shift\UpdateShiftRequest;
use App\Http\Resources\ShiftResource;
use App\Models\Shift;
use App\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ShiftController extends Controller
{
    /**
     * Inject the ShiftService.
     */
    public function __construct(
        protected ShiftService $shiftService
    ) {}

    /**
     * Display a listing of all master shifts.
     */
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Shift::class);

        $shifts = $this->shiftService->getAllShifts();

        return ShiftResource::collection($shifts);
    }

    /**
     * Display a listing of only active shifts (for Dropdowns).
     */
    public function active(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Shift::class);

        $shifts = $this->shiftService->getActiveShifts();

        return ShiftResource::collection($shifts);
    }

    /**
     * Store a newly created master shift in storage.
     */
    public function store(StoreShiftRequest $request): JsonResponse
    {
        $this->authorize('create', Shift::class);

        $shift = $this->shiftService->createShift($request->validated());

        return response()->json([
            'message' => 'Shift schedule created successfully.',
            'data' => ShiftResource::make($shift),
        ], Response::HTTP_CREATED);
    }

    /**
     * Update the specified master shift in storage.
     */
    public function update(UpdateShiftRequest $request, int $id): JsonResponse
    {
        $shift = Shift::query()->findOrFail($id);
        $this->authorize('update', $shift);

        $shift = $this->shiftService->updateShift($id, $request->validated());

        return response()->json([
            'message' => 'Shift schedule updated successfully.',
            'data' => ShiftResource::make($shift),
        ], Response::HTTP_OK);
    }

    /**
     * Remove the specified master shift from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $shift = Shift::query()->findOrFail($id);
        $this->authorize('delete', $shift);

        $this->shiftService->deleteShift($id);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
