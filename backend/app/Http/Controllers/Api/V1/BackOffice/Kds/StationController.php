<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Kds;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kds\DeleteKdsStationRequest;
use App\Http\Requests\Kds\StoreKdsStationRequest;
use App\Http\Requests\Kds\UpdateKdsStationRequest;
use App\Http\Resources\KdsStationResource;
use App\Models\KdsStation;
use App\Services\Kds\KdsStationService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StationController extends Controller
{
    public function __construct(
        private readonly KdsStationService $stations,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', KdsStation::class);

        return response()->json([
            'data' => KdsStationResource::collection(
                $this->stations->stationsForOutlet($this->outletContext->id(), true),
            )->resolve($request),
        ]);
    }

    public function store(StoreKdsStationRequest $request): JsonResponse
    {
        $this->authorize('create', KdsStation::class);

        $station = $this->stations->createStation(
            $this->outletContext->id(),
            $request->validated(),
        );

        return response()->json([
            'message' => 'KDS station created.',
            'data' => new KdsStationResource($station),
        ], 201);
    }

    public function update(UpdateKdsStationRequest $request, int $id): JsonResponse
    {
        $station = KdsStation::query()
            ->where('outlet_id', $this->outletContext->id())
            ->findOrFail($id);
        $this->authorize('update', $station);

        $updated = $this->stations->updateStation($station, $request->validated());

        return response()->json([
            'message' => 'KDS station updated.',
            'data' => new KdsStationResource($updated),
        ]);
    }

    public function destroy(DeleteKdsStationRequest $request, int $id): JsonResponse
    {
        $station = KdsStation::query()
            ->where('outlet_id', $this->outletContext->id())
            ->findOrFail($id);
        $this->authorize('delete', $station);

        $updated = $this->stations->deleteStation($station, $request->validated());

        return response()->json([
            'message' => 'KDS station deactivated.',
            'data' => new KdsStationResource($updated),
        ]);
    }
}
