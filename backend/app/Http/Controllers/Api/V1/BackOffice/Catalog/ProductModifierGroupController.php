<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\UpdateProductModifierGroupsRequest;
use App\Http\Resources\ProductModifierGroupResource;
use App\Models\ModifierGroup;
use App\Services\ProductModifierGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ProductModifierGroupController extends Controller
{
    public function __construct(
        private readonly ProductModifierGroupService $service
    ) {}

    public function index(int $product): AnonymousResourceCollection
    {
        $this->authorize('viewAttachments', ModifierGroup::class);

        return ProductModifierGroupResource::collection(
            $this->service->listForProduct($product)
        );
    }

    public function update(UpdateProductModifierGroupsRequest $request, int $product): JsonResponse
    {
        $this->authorize('attach', ModifierGroup::class);

        /** @var list<array<string, mixed>> $groups */
        $groups = $request->validated('groups');

        $attachments = $this->service->sync($product, $groups);

        return response()->json([
            'message' => 'Product modifier groups updated successfully.',
            'data' => ProductModifierGroupResource::collection($attachments),
        ], Response::HTTP_OK);
    }
}
