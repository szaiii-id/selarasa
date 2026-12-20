<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\ClearVariantRecipeRequest;
use App\Http\Requests\Catalog\CopyVariantRecipeRequest;
use App\Http\Requests\Catalog\PreviewVariantRecipeRequest;
use App\Http\Requests\Catalog\SaveVariantRecipeRequest;
use App\Http\Resources\RecipeInventoryResource;
use App\Http\Resources\RecipeResource;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Recipe\VariantRecipeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VariantRecipeController extends Controller
{
    public function __construct(
        private readonly VariantRecipeService $recipeService
    ) {}

    /**
     * Detail of one variant's recipe with the active outlet's HPP summary.
     * Inventory gets the composition through a cost-free resource.
     */
    public function show(Request $request, int $variant): JsonResponse
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('view', [VariantRecipe::class, $variantModel]);

        $detail = $this->recipeService->getRecipe($variantModel);

        if ($request->user()?->roleValue() === Role::Inventory->value) {
            return response()->json([
                'data' => new RecipeInventoryResource($detail),
            ], Response::HTTP_OK);
        }

        return response()->json([
            'data' => new RecipeResource($detail),
        ], Response::HTTP_OK);
    }

    /**
     * Compute the HPP of a draft without saving it.
     */
    public function preview(PreviewVariantRecipeRequest $request, int $variant): JsonResponse
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('preview', [VariantRecipe::class, $variantModel]);

        /** @var array<int, array<string, mixed>> $items */
        $items = $request->validated('items');

        $detail = $this->recipeService->preview($variantModel, $items);

        return response()->json([
            'data' => new RecipeResource($detail),
        ], Response::HTTP_OK);
    }

    /**
     * Atomically replace the recipe (optimistic lock via expected_version).
     */
    public function update(SaveVariantRecipeRequest $request, int $variant): JsonResponse
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('update', [VariantRecipe::class, $variantModel]);

        /** @var User $user */
        $user = $request->user();

        /** @var array<int, array<string, mixed>> $items */
        $items = $request->validated('items');

        $reason = $request->validated('reason');

        $result = $this->recipeService->save(
            $variantModel,
            $items,
            (int) $request->validated('expected_version'),
            is_string($reason) ? $reason : null,
            $user,
        );

        return response()->json([
            'changed' => $result['changed'],
            'data' => new RecipeResource($result['detail']),
        ], Response::HTTP_OK);
    }

    /**
     * Explicitly empty the recipe with a mandatory reason.
     */
    public function destroy(ClearVariantRecipeRequest $request, int $variant): JsonResponse
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('delete', [VariantRecipe::class, $variantModel]);

        /** @var User $user */
        $user = $request->user();

        $result = $this->recipeService->clear(
            $variantModel,
            (int) $request->validated('expected_version'),
            (string) $request->validated('reason'),
            $user,
        );

        return response()->json([
            'changed' => $result['changed'],
            'data' => new RecipeResource($result['detail']),
        ], Response::HTTP_OK);
    }

    /**
     * Copy another variant's recipe onto this one.
     */
    public function copy(CopyVariantRecipeRequest $request, int $variant): JsonResponse
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('copy', [VariantRecipe::class, $variantModel]);

        /** @var User $user */
        $user = $request->user();

        $reason = $request->validated('reason');

        $result = $this->recipeService->copy(
            $variantModel,
            (int) $request->validated('source_variant_id'),
            (int) $request->validated('expected_version'),
            is_string($reason) ? $reason : null,
            $user,
        );

        return response()->json([
            'changed' => $result['changed'],
            'data' => new RecipeResource($result['detail']),
        ], Response::HTTP_OK);
    }
}
