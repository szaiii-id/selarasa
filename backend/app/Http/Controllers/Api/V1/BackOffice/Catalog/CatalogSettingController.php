<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\UpdateCatalogSettingRequest;
use App\Http\Resources\CatalogSettingResource;
use App\Models\OutletCatalogSetting;
use App\Models\User;
use App\Services\CatalogSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CatalogSettingController extends Controller
{
    public function __construct(
        private readonly CatalogSettingService $catalogSettingService
    ) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorize('viewAny', OutletCatalogSetting::class);

        return response()->json([
            'data' => new CatalogSettingResource($this->catalogSettingService->current()),
        ], Response::HTTP_OK);
    }

    public function update(UpdateCatalogSettingRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $setting = $this->catalogSettingService->update(
            (string) $request->validated('target_food_cost_percent'),
            $user,
        );

        return response()->json([
            'message' => 'Catalog settings updated successfully.',
            'data' => new CatalogSettingResource($setting),
        ], Response::HTTP_OK);
    }
}
