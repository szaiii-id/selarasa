<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\DTOs\Recipe\RecipeOverviewRow;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexRecipeOverviewRequest;
use App\Http\Resources\RecipeOverviewInventoryResource;
use App\Http\Resources\RecipeOverviewResource;
use App\Services\Recipe\RecipeOverviewService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

class RecipeOverviewController extends Controller
{
    public function __construct(
        private readonly RecipeOverviewService $recipeOverviewService
    ) {}

    public function index(IndexRecipeOverviewRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->only([
                'search',
                'category_id',
                'stock_mode',
                'is_active',
                'has_recipe',
                'cost_status',
                'margin_status',
            ])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $perPage = (int) ($validated['per_page'] ?? 15);
        $page = (int) ($validated['page'] ?? 1);

        $rows = $this->recipeOverviewService->paginate($filters, $perPage, $page);

        return $this->resourceFor($request, $rows);
    }

    /**
     * Inventory reads the same rows through the cost-free resource.
     *
     * @param  LengthAwarePaginator<int, RecipeOverviewRow>  $rows
     */
    private function resourceFor(Request $request, LengthAwarePaginator $rows): AnonymousResourceCollection
    {
        if ($request->user()?->roleValue() === Role::Inventory->value) {
            return RecipeOverviewInventoryResource::collection($rows);
        }

        return RecipeOverviewResource::collection($rows);
    }
}
