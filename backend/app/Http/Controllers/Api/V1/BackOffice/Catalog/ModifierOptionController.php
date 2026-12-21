<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\StoreModifierOptionRequest;
use App\Http\Requests\Catalog\UpdateModifierOptionRequest;
use App\Http\Requests\Catalog\UpdateModifierOutletSettingRequest;
use App\Http\Resources\ModifierOptionResource;
use App\Http\Resources\OutletModifierOptionResource;
use App\Models\ModifierOption;
use App\Services\ModifierGroupService;
use App\Services\ModifierOptionService;
use App\Services\OutletModifierOptionService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ModifierOptionController extends Controller
{
    public function __construct(
        private readonly ModifierOptionService $optionService,
        private readonly ModifierGroupService $groupService,
        private readonly OutletModifierOptionService $outletService,
    ) {}

    public function store(StoreModifierOptionRequest $request, int $group): JsonResponse
    {
        $groupModel = $this->groupService->get($group);
        $this->authorize('create', ModifierOption::class);

        $option = $this->optionService->create($groupModel->id, $request->validated());

        return response()->json([
            'message' => 'Modifier option created successfully.',
            'data' => new ModifierOptionResource($option),
        ], Response::HTTP_CREATED);
    }

    public function update(UpdateModifierOptionRequest $request, int $option): JsonResponse
    {
        $model = $this->optionService->get($option);
        $this->authorize('update', $model);

        $updated = $this->optionService->update(
            $option,
            $request->validated(),
            (int) $request->validated('expected_version'),
        );

        return response()->json([
            'message' => 'Modifier option updated successfully.',
            'data' => new ModifierOptionResource($updated),
        ], Response::HTTP_OK);
    }

    public function destroy(int $option): JsonResponse
    {
        $model = $this->optionService->get($option);
        $this->authorize('delete', $model);

        $this->optionService->delete($option);

        return response()->json([
            'message' => 'Modifier option deleted successfully.',
        ], Response::HTTP_OK);
    }

    /**
     * Update the current outlet's price delta and availability for an option.
     */
    public function updateOutletSettings(UpdateModifierOutletSettingRequest $request, int $option): JsonResponse
    {
        $model = $this->optionService->get($option);
        $this->authorize('updateOutletSettings', $model);

        $setting = $this->outletService->updateForOption($model, $request->validated());

        return response()->json([
            'message' => 'Outlet modifier settings updated successfully.',
            'data' => new OutletModifierOptionResource($setting),
        ], Response::HTTP_OK);
    }
}
