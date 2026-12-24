<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Shift;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\StoreShiftRequest;
use App\Http\Requests\Shift\UpdateShiftRequest;
use App\Http\Resources\ShiftResource;
use App\Models\Shift;
use App\Services\ShiftService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ShiftController extends Controller
{
    public function __construct(
        protected ShiftService $shiftService,
        protected OutletContext $outletContext,
    ) {}

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Shift::class);

        $shifts = $this->shiftService->getAllShifts($this->outletContext->id());

        return ShiftResource::collection($shifts);
    }

    public function active(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Shift::class);

        $shifts = $this->shiftService->getActiveShifts($this->outletContext->id());

        return ShiftResource::collection($shifts);
    }

    public function store(StoreShiftRequest $request): JsonResponse
    {
        $this->authorize('create', Shift::class);

        $data = $request->validated();
        $data['outlet_id'] = $this->outletContext->id();

        $shift = $this->shiftService->createShift($data);

        return response()->json([
            'message' => 'Shift schedule created successfully.',
            'data' => ShiftResource::make($shift),
        ], Response::HTTP_CREATED);
    }

    public function update(UpdateShiftRequest $request, int $id): JsonResponse
    {
        $shift = Shift::query()->findOrFail($id);
        $this->authorize('update', $shift);

        if ((int) $shift->outlet_id !== $this->outletContext->id()) {
            abort(404);
        }

        $data = $request->validated();
        $data['outlet_id'] = $this->outletContext->id();

        $shift = $this->shiftService->updateShift($id, $data);

        return response()->json([
            'message' => 'Shift schedule updated successfully.',
            'data' => ShiftResource::make($shift),
        ], Response::HTTP_OK);
    }

    public function destroy(int $id): JsonResponse
    {
        $shift = Shift::query()->findOrFail($id);
        $this->authorize('delete', $shift);

        if ((int) $shift->outlet_id !== $this->outletContext->id()) {
            abort(404);
        }

        $this->shiftService->deleteShift($id);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
