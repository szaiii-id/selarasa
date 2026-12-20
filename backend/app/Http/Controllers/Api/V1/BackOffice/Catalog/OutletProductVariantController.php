<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\UpdateOutletProductVariantRequest;
use App\Http\Resources\OutletProductVariantResource;
use App\Services\OutletProductVariantService;
use App\Services\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class OutletProductVariantController extends Controller
{
    public function __construct(
        protected ProductVariantService $variantService,
        protected OutletProductVariantService $outletService
    ) {}

    /**
     * Update the current outlet's price and availability for a variant.
     */
    public function update(UpdateOutletProductVariantRequest $request, int $variant): JsonResponse
    {
        $variantModel = $this->variantService->getVariantById($variant);
        $this->authorize('updateOutletSettings', $variantModel);

        $setting = $this->outletService->updateForVariant($variantModel, $request->validated());

        return response()->json([
            'message' => 'Outlet variant settings updated successfully.',
            'data' => new OutletProductVariantResource($setting),
        ], Response::HTTP_OK);
    }
}
