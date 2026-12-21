<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\Unit;
use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;

/**
 * Resolves conversions over the unit graph.
 *
 * Global rules (ingredient_id = NULL) apply to every ingredient; rules bound
 * to an ingredient shadow global rules for the same ordered unit pair and are
 * preferred while searching. All factor arithmetic uses bcmath at an internal
 * scale of 8 to avoid float drift.
 */
class UnitConversionService
{
    private const SCALE = 8;

    /**
     * Resolution cache keyed by "ingredient|from|to".
     *
     * @var array<string, array{factor: string, path: list<array<string, mixed>>, edge_ids: list<int>}>
     */
    private array $resolutionCache = [];

    /**
     * Active edges preloaded by a list endpoint; when set, resolution never
     * queries per unit pair. Null means "read from the repository".
     *
     * @var Collection<int, UnitConversion>|null
     */
    private ?Collection $preloadedEdges = null;

    /**
     * Unit codes already known in this instance, keyed by unit id. Prefilled
     * from preloaded edges and memoized on lookup so a batch never queries
     * the units table per line.
     *
     * @var array<int, string>
     */
    private array $unitCodeCache = [];

    public function __construct(
        protected UnitConversionRepositoryInterface $conversionRepository
    ) {}

    /**
     * Conversion factor from one unit to another as a normalized bcmath
     * string, e.g. "1000" for KG -> G and "0.001" for G -> KG.
     */
    public function factor(Unit $from, Unit $to, ?int $ingredientId = null): string
    {
        if ($from->is($to)) {
            return '1';
        }

        $this->assertConversionAllowed($from, $to, $ingredientId);

        return $this->resolve($from, $to, $ingredientId)['factor'];
    }

    /**
     * The hop-by-hop chain behind a conversion, for UI summaries.
     *
     * @return list<array<string, mixed>>
     */
    public function path(Unit $from, Unit $to, ?int $ingredientId = null): array
    {
        if ($from->is($to)) {
            return [];
        }

        $this->assertConversionAllowed($from, $to, $ingredientId);

        return $this->resolve($from, $to, $ingredientId)['path'];
    }

    /**
     * Ids of the active conversion edges on the shortest path, in hop order.
     * Used by recipe writes to shared-lock every edge the line depends on
     * before inserting the recipe line.
     *
     * @return list<int>
     */
    public function pathConversionIds(Unit $from, Unit $to, ?int $ingredientId = null): array
    {
        if ($from->is($to)) {
            return [];
        }

        $this->assertConversionAllowed($from, $to, $ingredientId);

        return $this->resolve($from, $to, $ingredientId)['edge_ids'];
    }

    /**
     * Whether a conversion path still exists once one edge is removed.
     *
     * Used before deleting or deactivating a conversion: the candidate edge
     * is dropped from the same merged global/ingredient graph that factor()
     * walks, so the answer matches what recipes resolve after the write.
     */
    public function hasPathWithout(Unit $from, Unit $to, ?int $ingredientId, int $excludedConversionId): bool
    {
        if ($from->is($to)) {
            return true;
        }

        $edges = $this->conversionRepository->getActiveForIngredient($ingredientId)
            ->where('id', '!=', $excludedConversionId);

        if ($this->crossesMassAndVolume($from, $to)) {
            $edges = $edges->filter(
                fn (UnitConversion $edge): bool => $edge->ingredient_id !== null
                    || $edge->fromUnit->dimension === $edge->toUnit->dimension
            );
        }

        return $this->findShortestPath(
            $from->id,
            $to->id,
            $this->buildAdjacency($this->mergeEdges($edges, $ingredientId))
        ) !== null;
    }

    /**
     * @throws UnitConversionNotAllowedException on incompatible dimensions or a missing path
     */
    public function assertConversionAllowed(Unit $from, Unit $to, ?int $ingredientId = null): void
    {
        $this->assertDimensionsCompatible($from, $to, $ingredientId);

        if ($from->is($to)) {
            return;
        }

        $this->resolve($from, $to, $ingredientId);
    }

    /**
     * Guard for create/update: rejects an edge that would close a directed
     * cycle, taking global and ingredient-specific rules into account.
     *
     * @throws UnitConversionNotAllowedException
     */
    public function assertNoCycle(
        int $fromId,
        int $toId,
        ?int $ingredientId = null,
        ?int $ignoreConversionId = null
    ): void {
        if ($fromId === $toId) {
            throw UnitConversionNotAllowedException::selfConversion();
        }

        $edges = $this->conversionRepository->getAllActive();

        if ($ignoreConversionId !== null) {
            $edges = $edges->where('id', '!=', $ignoreConversionId);
        }

        // A global edge affects every ingredient, so each scope that already
        // has specific rules must stay acyclic. An ingredient edge only
        // affects its own scope.
        $scopes = $ingredientId !== null
            ? [$ingredientId]
            : [null, ...$edges->pluck('ingredient_id')->filter()->unique()->values()->all()];

        foreach ($scopes as $scope) {
            $adjacency = [];

            foreach ($this->mergeEdges($edges, $scope) as $edge) {
                $adjacency[$edge->from_unit_id][] = $edge->to_unit_id;
            }

            if ($this->isReachable($toId, $fromId, $adjacency)) {
                throw UnitConversionNotAllowedException::cycle(
                    $this->unitCode($fromId),
                    $this->unitCode($toId),
                    $scope
                );
            }
        }
    }

    /**
     * Drop cached resolutions (call after conversions or units change).
     */
    public function flushCache(): void
    {
        $this->resolutionCache = [];
        $this->unitCodeCache = [];
        $this->preloadedEdges = null;
    }

    /**
     * Preload the active edge set for the rest of this instance's lifetime.
     *
     * List endpoints that resolve many recipes in one request call this once
     * with every active edge (all scopes); mergeEdges still filters per
     * ingredient, so resolution semantics do not change - only the query
     * count stops growing with the number of lines. Read-only flows only:
     * the edges are never refreshed after a write.
     *
     * @param  Collection<int, UnitConversion>  $edges
     */
    public function primeActiveEdges(Collection $edges): void
    {
        $this->preloadedEdges = $edges;
        $this->resolutionCache = [];

        foreach ($edges as $edge) {
            $this->unitCodeCache[(int) $edge->from_unit_id] = (string) $edge->fromUnit->code;
            $this->unitCodeCache[(int) $edge->to_unit_id] = (string) $edge->toUnit->code;
        }
    }

    /**
     * @return array{factor: string, path: list<array<string, mixed>>, edge_ids: list<int>}
     */
    private function resolve(Unit $from, Unit $to, ?int $ingredientId): array
    {
        $key = sprintf('%s:%d:%d', $ingredientId ?? 'global', $from->id, $to->id);

        if (isset($this->resolutionCache[$key])) {
            return $this->resolutionCache[$key];
        }

        $edges = $this->mergeEdges(
            $this->preloadedEdges ?? $this->conversionRepository->getActiveForIngredient($ingredientId),
            $ingredientId
        );

        // Mass <-> volume needs a density, which only an ingredient-specific
        // rule can express. Global edges must never bridge those dimensions,
        // even when the request carries an ingredient context.
        if ($this->crossesMassAndVolume($from, $to)) {
            $edges = $edges->filter(
                fn (UnitConversion $edge): bool => $edge->ingredient_id !== null
                    || $edge->fromUnit->dimension === $edge->toUnit->dimension
            );
        }

        $resolution = $this->findShortestPath($from->id, $to->id, $this->buildAdjacency($edges));

        if ($resolution === null) {
            throw UnitConversionNotAllowedException::noPath($from->code, $to->code, $ingredientId);
        }

        return $this->resolutionCache[$key] = $resolution;
    }

    private function crossesMassAndVolume(Unit $from, Unit $to): bool
    {
        $dimensions = [$from->dimension, $to->dimension];
        sort($dimensions);

        return $dimensions === ['mass', 'volume'];
    }

    /**
     * Keep global rules plus the rules of one scope, with the specific rule
     * winning when both define the same ordered pair.
     *
     * @param  Collection<int, UnitConversion>  $edges
     * @return Collection<int, UnitConversion>
     */
    private function mergeEdges(Collection $edges, ?int $ingredientId): Collection
    {
        return $edges
            ->filter(fn (UnitConversion $edge): bool => $edge->ingredient_id === null
                || $edge->ingredient_id === $ingredientId)
            ->sortBy(fn (UnitConversion $edge): int => $edge->ingredient_id === null ? 0 : 1)
            ->reduce(function (Collection $carry, UnitConversion $edge): Collection {
                $carry->put($edge->from_unit_id.':'.$edge->to_unit_id, $edge);

                return $carry;
            }, new Collection);
    }

    /**
     * Bidirectional traversal list: each stored edge can be walked forwards
     * (multiply) or backwards (divide). Forward hops are listed first so a
     * direct rule wins over the reverse of its counterpart.
     *
     * @param  Collection<int, UnitConversion>  $edges
     * @return array<int, list<array{to: int, to_code: string, factor: string, edge: UnitConversion, direction: string}>>
     */
    private function buildAdjacency(Collection $edges): array
    {
        $adjacency = [];
        $reverse = [];

        foreach ($edges as $edge) {
            $multiplier = (string) $edge->multiplier;

            $adjacency[$edge->from_unit_id][] = [
                'to' => $edge->to_unit_id,
                'to_code' => $edge->toUnit->code,
                'factor' => $multiplier,
                'edge' => $edge,
                'direction' => 'forward',
            ];

            $reverse[$edge->to_unit_id][] = [
                'to' => $edge->from_unit_id,
                'to_code' => $edge->fromUnit->code,
                'factor' => bcdiv('1', $multiplier, self::SCALE),
                'edge' => $edge,
                'direction' => 'reverse',
            ];
        }

        // Forward hops are appended first so a direct rule wins over the
        // reverse of its counterpart during the search.
        foreach ($reverse as $unitId => $hops) {
            $adjacency[$unitId] = array_merge($adjacency[$unitId] ?? [], $hops);
        }

        return $adjacency;
    }

    /**
     * Breadth-first search over the undirected view of the graph.
     *
     * @param  array<int, list<array{to: int, to_code: string, factor: string, edge: UnitConversion, direction: string}>>  $adjacency
     * @return array{factor: string, path: list<array<string, mixed>>, edge_ids: list<int>}|null
     */
    private function findShortestPath(int $fromId, int $toId, array $adjacency): ?array
    {
        $fromCode = $this->unitCode($fromId);

        /** @var array<int, true> $visited */
        $visited = [$fromId => true];

        /** @var list<array{id: int, code: string, factor: string, path: list<array<string, mixed>>, edge_ids: list<int>}> $queue */
        $queue = [['id' => $fromId, 'code' => $fromCode, 'factor' => '1', 'path' => [], 'edge_ids' => []]];

        while ($queue !== []) {
            $current = array_shift($queue);

            if ($current['id'] === $toId) {
                return [
                    'factor' => $this->normalize($current['factor']),
                    'path' => $current['path'],
                    'edge_ids' => $current['edge_ids'],
                ];
            }

            foreach ($adjacency[$current['id']] ?? [] as $hop) {
                if (isset($visited[$hop['to']])) {
                    continue;
                }

                $visited[$hop['to']] = true;

                $queue[] = [
                    'id' => $hop['to'],
                    'code' => $hop['to_code'],
                    'factor' => bcmul($current['factor'], $hop['factor'], self::SCALE),
                    'path' => [
                        ...$current['path'],
                        [
                            'from_unit_id' => $current['id'],
                            'from_unit_code' => $current['code'],
                            'to_unit_id' => $hop['to'],
                            'to_unit_code' => $hop['to_code'],
                            'multiplier' => (string) $hop['edge']->multiplier,
                            'factor' => $this->normalize($hop['factor']),
                            'direction' => $hop['direction'],
                            'scope' => $hop['edge']->ingredient_id === null ? 'global' : 'ingredient',
                        ],
                    ],
                    'edge_ids' => [...$current['edge_ids'], (int) $hop['edge']->id],
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<int, list<int>>  $adjacency
     */
    private function isReachable(int $fromId, int $toId, array $adjacency): bool
    {
        if ($fromId === $toId) {
            return true;
        }

        $visited = [$fromId => true];
        $queue = [$fromId];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($adjacency[$current] ?? [] as $neighbor) {
                if ($neighbor === $toId) {
                    return true;
                }

                if (isset($visited[$neighbor])) {
                    continue;
                }

                $visited[$neighbor] = true;
                $queue[] = $neighbor;
            }
        }

        return false;
    }

    /**
     * Validate only the dimension pairing (used before writing a new edge,
     * when no path exists yet).
     *
     * @throws UnitConversionNotAllowedException
     */
    public function assertDimensionsCompatible(Unit $from, Unit $to, ?int $ingredientId = null): void
    {
        if ($from->dimension === $to->dimension) {
            return;
        }

        $dimensions = [$from->dimension, $to->dimension];
        sort($dimensions);

        if (in_array('packaging', $dimensions, true)) {
            $other = $dimensions[0] === 'packaging' ? $dimensions[1] : $dimensions[0];

            // Packaging is a container count: it converts freely to count
            // units, while packaging <-> mass/volume depends on the ingredient
            // inside and therefore needs an ingredient-specific rule.
            if ($other === 'count' || $ingredientId !== null) {
                return;
            }

            throw UnitConversionNotAllowedException::packagingRequiresIngredient($from->code, $to->code);
        }

        // Mass <-> volume is a density conversion: it is only meaningful with
        // an ingredient context, and resolution drops global edges bridging
        // those dimensions so an ingredient-specific rule must exist.
        if ($dimensions === ['mass', 'volume'] && $ingredientId !== null) {
            return;
        }

        throw UnitConversionNotAllowedException::incompatibleDimensions(
            $from->code,
            $to->code,
            $from->dimension,
            $to->dimension
        );
    }

    /**
     * Trim bcmath padding without touching significant digits:
     * "1000.00000000" -> "1000", "0.00100000" -> "0.001".
     */
    private function normalize(string $number): string
    {
        if (! str_contains($number, '.')) {
            return $number;
        }

        $trimmed = rtrim(rtrim($number, '0'), '.');

        return $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
    }

    private function unitCode(int $unitId): string
    {
        if (isset($this->unitCodeCache[$unitId])) {
            return $this->unitCodeCache[$unitId];
        }

        $code = Unit::query()->whereKey($unitId)->value('code');

        return $this->unitCodeCache[$unitId] = is_string($code) ? $code : '#'.$unitId;
    }
}
