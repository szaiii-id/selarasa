<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Read model of the POS catalog for the outlet resolved from the open shift.
 *
 * Visibility (locked rules):
 * - inactive product/variant/group/option -> hidden;
 * - outlet sold out -> shown as "Habis" (still returned);
 * - not available on this channel or no channel price -> hidden.
 *
 * A variant is not orderable when a required modifier group (effective
 * min_select from the product pivot override) has fewer available options
 * than it needs.
 */
final class PosCatalogService
{
    public function __construct(
        private readonly OutletContext $outletContext,
    ) {}

    /**
     * @return Collection<int, SalesChannel>
     */
    public function channels(): Collection
    {
        return $this->activeChannels();
    }

    /**
     * Full visible catalog of one channel for the offline bootstrap snapshot.
     * Same cashier-safe shape as the catalog endpoint, ordered by id so the
     * derived catalog_version is deterministic.
     *
     * @return list<array<string, mixed>>
     */
    public function snapshotProducts(SalesChannel $channel): array
    {
        $products = Product::query()
            ->where('is_active', true)
            ->whereHas('variants', fn (Builder $query) => $this->constrainVisibleVariants($query, $channel))
            ->with(['category'])
            ->orderBy('id')
            ->get();

        $paginator = new LengthAwarePaginator(
            $products,
            $products->count(),
            max(1, $products->count()),
            1,
        );

        return $this->hydrate($paginator, $channel);
    }

    public function resolveChannel(?int $channelId): SalesChannel
    {
        if ($channelId !== null) {
            $channel = $this->activeChannels()->firstWhere('id', $channelId);

            if ($channel === null) {
                throw ValidationException::withMessages([
                    'channel_id' => 'The selected channel is inactive or does not exist for this outlet.',
                ]);
            }

            return $channel;
        }

        $channels = $this->activeChannels();
        $channel = $channels->firstWhere('is_default', true) ?? $channels->first();

        if ($channel === null) {
            throw ValidationException::withMessages([
                'channel_id' => 'No active sales channel for this outlet.',
            ]);
        }

        return $channel;
    }

    /**
     * @return Collection<int, ProductCategory>
     */
    public function categories(SalesChannel $channel): Collection
    {
        return ProductCategory::query()
            ->whereHas('products', fn (Builder $query) => $this->constrainVisibleProducts($query, $channel))
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array<string, mixed>
     * }
     */
    public function products(SalesChannel $channel, array $filters, int $perPage): array
    {
        $paginator = Product::query()
            ->where('is_active', true)
            ->when(
                isset($filters['category_id']),
                fn (Builder $query) => $query->where('category_id', $filters['category_id'])
            )
            ->when(
                isset($filters['search']) && $filters['search'] !== '',
                fn (Builder $query) => $query->where(function (Builder $inner) use ($filters): void {
                    $inner->where('name', 'ilike', '%'.$filters['search'].'%')
                        ->orWhereHas('variants', fn (Builder $variant) => $variant
                            ->where('name', 'ilike', '%'.$filters['search'].'%')
                            ->orWhere('sku', 'ilike', '%'.$filters['search'].'%'));
                })
            )
            ->whereHas('variants', fn (Builder $query) => $this->constrainVisibleVariants($query, $channel))
            ->with(['category'])
            ->orderBy('name')
            ->paginate(max(1, $perPage));

        return [
            'data' => $this->hydrate($paginator, $channel),
            'meta' => $this->meta($paginator, $channel),
        ];
    }

    /**
     * Channel active in the master AND opened for this outlet.
     *
     * @return Collection<int, SalesChannel>
     */
    private function activeChannels(): Collection
    {
        return SalesChannel::query()
            ->active()
            ->whereHas(
                'outletConfigs',
                fn (Builder $query) => $query
                    ->where('outlet_id', $this->outletContext->id())
                    ->where('is_active', true)
            )
            ->ordered()
            ->get();
    }

    private function constrainVisibleProducts(Builder $query, SalesChannel $channel): void
    {
        $query->where('is_active', true)
            ->whereHas('variants', fn (Builder $variant) => $this->constrainVisibleVariants($variant, $channel));
    }

    /**
     * A variant is visible when it is active, assigned to the outlet and has
     * an available price row on this channel. Outlet-level availability is
     * NOT required here: a sold-out item stays visible as "Habis".
     */
    private function constrainVisibleVariants(Builder $query, SalesChannel $channel): void
    {
        $outletId = $this->outletContext->id();

        $query->where('is_active', true)
            ->whereExists(fn ($sub) => $sub
                ->selectRaw('1')
                ->from('outlet_product_variants')
                ->whereColumn('outlet_product_variants.product_variant_id', 'product_variants.id')
                ->where('outlet_product_variants.outlet_id', $outletId))
            ->whereExists(fn ($sub) => $sub
                ->selectRaw('1')
                ->from('outlet_variant_channel_prices')
                ->whereColumn('outlet_variant_channel_prices.product_variant_id', 'product_variants.id')
                ->where('outlet_variant_channel_prices.outlet_id', $outletId)
                ->where('outlet_variant_channel_prices.sales_channel_id', $channel->id)
                ->where('outlet_variant_channel_prices.is_available_on_channel', true));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hydrate(LengthAwarePaginator $paginator, SalesChannel $channel): array
    {
        $outletId = $this->outletContext->id();

        /** @var Collection<int, Product> $products */
        $products = $paginator->getCollection();

        $productIds = $products->pluck('id')->all();

        // Visible variants are resolved once and then eager loaded by id: the
        // load() callback receives a relation, not a query builder.
        $visibleVariantIds = ProductVariant::query()
            ->whereIn('product_id', $productIds)
            ->where(fn (Builder $query) => $this->constrainVisibleVariants($query, $channel))
            ->pluck('id')
            ->all();

        $products->load([
            'variants' => fn ($query) => $query->whereIn('id', $visibleVariantIds),
            'modifierGroups',
        ]);

        $variantIds = $products->flatMap(fn (Product $product) => $product->variants->pluck('id'))
            ->unique()->values()->all();
        $groupIds = $products->flatMap(fn (Product $product) => $product->modifierGroups->pluck('id'))
            ->unique()->values()->all();

        $outletVariants = OutletProductVariant::query()
            ->where('outlet_id', $outletId)
            ->whereIn('product_variant_id', $variantIds)
            ->get()->keyBy('product_variant_id');

        $channelVariants = OutletVariantChannelPrice::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channel->id)
            ->whereIn('product_variant_id', $variantIds)
            ->get()->keyBy('product_variant_id');

        $options = ModifierOption::query()
            ->whereIn('modifier_group_id', $groupIds)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('modifier_group_id');

        $optionIds = $options->flatten()->pluck('id')->all();

        $outletOptions = OutletModifierOption::query()
            ->where('outlet_id', $outletId)
            ->whereIn('modifier_option_id', $optionIds)
            ->get()->keyBy('modifier_option_id');

        $channelOptions = OutletModifierChannelPrice::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channel->id)
            ->whereIn('modifier_option_id', $optionIds)
            ->get()->keyBy('modifier_option_id');

        return $products->map(function (Product $product) use (
            $outletVariants,
            $channelVariants,
            $options,
            $outletOptions,
            $channelOptions,
        ): array {
            $groups = $product->modifierGroups
                ->where('is_active', true)
                ->sort(fn ($a, $b) => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id])
                ->values();

            $blocking = $this->blockingGroupIds($groups, $options, $outletOptions, $channelOptions);

            $variants = $product->variants
                ->map(function ($variant) use ($groups, $options, $outletVariants, $channelVariants, $outletOptions, $channelOptions, $blocking): ?array {
                    $outletRow = $outletVariants->get((int) $variant->id);
                    $channelRow = $channelVariants->get((int) $variant->id);

                    if ($outletRow === null || $channelRow === null) {
                        return null;
                    }

                    return [
                        'id' => $variant->id,
                        'name' => $variant->name,
                        'sku' => $variant->sku,
                        'price' => (string) $channelRow->price,
                        'status' => $outletRow->is_available ? 'available' : 'outlet_sold_out',
                        'is_orderable' => $blocking === [],
                        'blocking_reason' => $blocking === [] ? null : 'modifier_unavailable',
                        'blocking_group_ids' => $blocking,
                        'modifier_groups' => $this->modifierGroupsPayload(
                            $groups,
                            $options,
                            $outletOptions,
                            $channelOptions,
                        ),
                    ];
                })
                ->filter()
                ->values()
                ->all();

            return [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category !== null
                    ? ['id' => $product->category->id, 'name' => $product->category->name]
                    : null,
                'image_url' => $product->image_path !== null
                    ? Storage::disk((string) config('catalog.media_disk', 'public'))->url($product->image_path)
                    : null,
                'is_taxable' => (bool) $product->is_taxable,
                'is_service_chargeable' => (bool) $product->is_service_chargeable,
                'variants' => $variants,
            ];
        })->filter(fn (array $product) => $product['variants'] !== [])->values()->all();
    }

    /**
     * Required groups whose available options are fewer than their effective
     * minimum. Order follows group sort_order then id (deterministic).
     *
     * @param  Collection<int, ModifierGroup>  $groups
     * @param  \Illuminate\Support\Collection<int, Collection<int, ModifierOption>>  $options
     * @param  \Illuminate\Support\Collection<int, OutletModifierOption>  $outletOptions
     * @param  \Illuminate\Support\Collection<int, OutletModifierChannelPrice>  $channelOptions
     * @return list<int>
     */
    private function blockingGroupIds(
        Collection $groups,
        \Illuminate\Support\Collection $options,
        \Illuminate\Support\Collection $outletOptions,
        \Illuminate\Support\Collection $channelOptions,
    ): array {
        $blocking = [];

        foreach ($groups as $group) {
            $min = (int) ($group->pivot->min_select_override ?? $group->min_select);

            if ($min <= 0) {
                continue;
            }

            $available = $options->get($group->id, collect())
                ->filter(function (ModifierOption $option) use ($outletOptions, $channelOptions): bool {
                    return (bool) $outletOptions->get($option->id)?->is_available
                        && (bool) $channelOptions->get($option->id)?->is_available_on_channel;
                })
                ->count();

            if ($available < $min) {
                $blocking[] = $group->id;
            }
        }

        return $blocking;
    }

    /**
     * Only options sold on this channel are exposed; an outlet sold-out option
     * stays visible (disabled) with its status.
     *
     * @param  Collection<int, ModifierGroup>  $groups
     * @param  \Illuminate\Support\Collection<int, Collection<int, ModifierOption>>  $options
     * @param  \Illuminate\Support\Collection<int, OutletModifierOption>  $outletOptions
     * @param  \Illuminate\Support\Collection<int, OutletModifierChannelPrice>  $channelOptions
     * @return list<array<string, mixed>>
     */
    private function modifierGroupsPayload(
        Collection $groups,
        \Illuminate\Support\Collection $options,
        \Illuminate\Support\Collection $outletOptions,
        \Illuminate\Support\Collection $channelOptions,
    ): array {
        return $groups->map(function ($group) use ($options, $outletOptions, $channelOptions): array {
            $visibleOptions = $options->get($group->id, collect())
                ->map(function (ModifierOption $option) use ($outletOptions, $channelOptions): ?array {
                    $channelOption = $channelOptions->get($option->id);

                    if ($channelOption === null || ! $channelOption->is_available_on_channel) {
                        return null;
                    }

                    $outletOption = $outletOptions->get($option->id);

                    return [
                        'id' => $option->id,
                        'name' => $option->name,
                        'price_delta' => (string) $channelOption->price_delta,
                        'status' => $outletOption?->is_available ? 'available' : 'outlet_sold_out',
                    ];
                })
                ->filter()
                ->values()
                ->all();

            return [
                'id' => $group->id,
                'name' => $group->name,
                'selection_type' => $group->selection_type,
                'effective_min_select' => (int) ($group->pivot->min_select_override ?? $group->min_select),
                'effective_max_select' => (int) ($group->pivot->max_select_override ?? $group->max_select),
                'options' => $visibleOptions,
            ];
        })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(LengthAwarePaginator $paginator, SalesChannel $channel): array
    {
        $user = request()->user();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'channel' => ['id' => $channel->id, 'code' => $channel->code, 'name' => $channel->name],
            'generated_at' => now()->toIso8601String(),
        ];

        if ($user !== null && in_array($user->role, [Role::Admin, Role::Manager], true)) {
            $meta['hidden_missing_price_count'] = $this->hiddenMissingPriceCount($channel);
        }

        return $meta;
    }

    /**
     * Variants that exist at the outlet but have no price row on this channel
     * (they are hidden from the grid). Channel-unavailable rows are not
     * counted here.
     */
    private function hiddenMissingPriceCount(SalesChannel $channel): int
    {
        $outletId = $this->outletContext->id();

        return OutletProductVariant::query()
            ->where('outlet_id', $outletId)
            ->whereHas('productVariant', fn (Builder $query) => $query->where('is_active', true))
            ->whereNotExists(fn ($sub) => $sub
                ->selectRaw('1')
                ->from('outlet_variant_channel_prices')
                ->whereColumn('outlet_variant_channel_prices.product_variant_id', 'outlet_product_variants.product_variant_id')
                ->where('outlet_variant_channel_prices.outlet_id', $outletId)
                ->where('outlet_variant_channel_prices.sales_channel_id', $channel->id))
            ->count();
    }
}
