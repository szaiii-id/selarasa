<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexRecipeRevisionRequest;
use App\Http\Resources\RecipeRevisionDetailResource;
use App\Http\Resources\RecipeRevisionResource;
use App\Models\VariantRecipe;
use App\Services\Recipe\RecipeRevisionService;
use App\Services\Recipe\VariantRecipeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class RecipeRevisionController extends Controller
{
    public function __construct(
        private readonly VariantRecipeService $recipeService,
        private readonly RecipeRevisionService $revisionService,
    ) {}

    public function index(IndexRecipeRevisionRequest $request, int $variant): AnonymousResourceCollection
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('view', [VariantRecipe::class, $variantModel]);

        $perPage = (int) ($request->validated('per_page') ?? 15);

        return RecipeRevisionResource::collection(
            $this->revisionService->paginate($variantModel, $perPage)
        );
    }

    public function show(int $variant, int $revision): JsonResponse
    {
        $variantModel = $this->recipeService->findVariant($variant);
        $this->authorize('view', [VariantRecipe::class, $variantModel]);

        return response()->json([
            'data' => new RecipeRevisionDetailResource(
                $this->revisionService->detail($variantModel, $revision)
            ),
        ], Response::HTTP_OK);
    }
}
