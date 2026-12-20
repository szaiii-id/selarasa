<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\Contracts\Repositories\OutletCatalogSettingRepositoryInterface;
use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\DTOs\Recipe\RecipeOverviewRow;
use App\Models\OutletProductVariant;
use App\Models\ProductVariant;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Paginated recipe overview for the back office.
 *
 * A page is resolved in batch: relations are eager loaded by the repository,
 * the conversion graph is primed once and the outlet setting is read once, so
 * the query count does not grow with the number of variants or lines.
 *
 * Financial status filters (admin/manager only) depend on the resolved HPP,
 * so when one is present the filtered set is resolved and paginated in PHP
 * instead of duplicating the cost engine in SQL.
 */
final class RecipeOverviewService
{
    public function __construct(
        private readonly VariantRecipeRepositoryInterface $repository,
        private readonly UnitConversionRepositoryInterface $conversionRepository,
        private readonly OutletCatalogSettingRepositoryInterface $settingRepository,
        private readonly VariantRecipeService $variantRecipeService,
        private readonly OutletContext $outletContext,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, RecipeOverviewRow>
     */
    public function paginate(array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        if (! isset($filters['cost_status']) && ! isset($filters['margin_status'])) {
            $variants = $this->repository->paginateOverview($filters, $perPage);

            return new LengthAwarePaginator(
                $this->rows($variants->getCollection()),
                $variants->total(),
                $variants->perPage(),
                $variants->currentPage(),
                ['path' => $variants->path(), 'query' => request()->query()],
            );
        }

        $rows = $this->rows($this->repository->allForOverview($filters))
            ->filter(fn (RecipeOverviewRow $row): bool => $this->matchesFinancialFilters($row, $filters))
            ->values();

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()],
        );
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     * @return SupportCollection<int, RecipeOverviewRow>
     */
    private function rows(Collection $variants): SupportCollection
    {
        if ($variants->isEmpty()) {
            return new SupportCollection;
        }

        $materialIds = [];

        foreach ($variants as $variant) {
            foreach ($variant->recipes as $line) {
                $materialIds[] = (int) $line->raw_material_id;
            }
        }

        // One query set for the whole page: the resolver and the display path
        // both read from this preloaded conversion graph.
        $this->variantRecipeService->primeConversionGraph(
            $this->conversionRepository->getActiveForIngredients(array_values(array_unique($materialIds)))
        );

        $setting = $this->settingRepository->findByOutletId($this->outletContext->id());
        $target = $setting !== null ? (string) $setting->target_food_cost_percent : null;

        return $variants->map(function (ProductVariant $variant) use ($target): RecipeOverviewRow {
            $outletVariant = $variant->outletSettings->first();

            return new RecipeOverviewRow(
                variant: $variant,
                detail: $this->variantRecipeService->detailFromLoaded(
                    $variant,
                    $outletVariant instanceof OutletProductVariant ? $outletVariant : null,
                    $target,
                ),
                hasRecipe: $variant->recipes->isNotEmpty(),
            );
        })->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function matchesFinancialFilters(RecipeOverviewRow $row, array $filters): bool
    {
        $summary = $row->detail->summary;

        if (isset($filters['cost_status']) && $summary->costStatus !== $filters['cost_status']) {
            return false;
        }

        if (isset($filters['margin_status']) && $summary->marginStatus !== $filters['margin_status']) {
            return false;
        }

        return true;
    }
}
