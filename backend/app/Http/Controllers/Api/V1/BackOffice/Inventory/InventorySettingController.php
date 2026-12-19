<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\UpdateInventorySettingRequest;
use App\Http\Resources\InventorySettingResource;
use App\Models\InventorySetting;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class InventorySettingController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    public function show(): JsonResponse
    {
        $this->authorize('viewAny', InventorySetting::class);

        return response()->json([
            'data' => new InventorySettingResource($this->inventoryService->getInventorySettings()),
        ], Response::HTTP_OK);
    }

    public function update(UpdateInventorySettingRequest $request): JsonResponse
    {
        $setting = $this->inventoryService->getInventorySettings();
        $this->authorize('update', $setting);

        $setting = $this->inventoryService->updateInventorySettings($request->validated());

        return response()->json([
            'message' => 'Inventory settings updated successfully.',
            'data' => new InventorySettingResource($setting),
        ], Response::HTTP_OK);
    }
}
