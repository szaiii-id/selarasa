<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\SimulateModifierRequest;
use App\Http\Resources\ModifierSimulationResource;
use App\Models\ModifierOption;
use App\Services\Recipe\ModifierSimulationService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ModifierSimulationController extends Controller
{
    public function __construct(
        private readonly ModifierSimulationService $simulationService
    ) {}

    /**
     * Simulate HPP, price and margin of a variant with modifier options.
     * Inventory is denied: the response carries cost and margin figures.
     */
    public function store(SimulateModifierRequest $request): JsonResponse
    {
        $this->authorize('simulate', ModifierOption::class);

        $result = $this->simulationService->simulate($request->validated());

        return response()->json([
            'data' => new ModifierSimulationResource($result),
        ], Response::HTTP_OK);
    }
}
