<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\DTOs\Recipe\RecipeRevisionDetailResult;
use App\Models\ProductVariant;
use App\Models\VariantRecipeRevision;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Read side of the append-only recipe revision log.
 */
final class RecipeRevisionService
{
    public function __construct(
        private readonly VariantRecipeRepositoryInterface $repository,
    ) {}

    /**
     * @return LengthAwarePaginator<int, VariantRecipeRevision>
     */
    public function paginate(ProductVariant $variant, int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateRevisions((int) $variant->id, $perPage);
    }

    public function detail(ProductVariant $variant, int $revisionId): RecipeRevisionDetailResult
    {
        $revision = $this->repository->findRevision((int) $variant->id, $revisionId);

        if (! $revision instanceof VariantRecipeRevision) {
            throw new ModelNotFoundException(
                "Recipe revision {$revisionId} not found for variant {$variant->id}."
            );
        }

        $previous = $this->repository->previousRevision((int) $variant->id, (int) $revision->version);

        // Without a previous snapshot there is nothing to compare against:
        // report no diff instead of pretending every line was added.
        $diff = $previous instanceof VariantRecipeRevision
            ? $this->diff(
                $this->snapshotItems($previous),
                $this->snapshotItems($revision),
            )
            : ['added' => [], 'removed' => [], 'changed' => []];

        return new RecipeRevisionDetailResult(
            revision: $revision,
            previous: $previous,
            added: $diff['added'],
            removed: $diff['removed'],
            changed: $diff['changed'],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshotItems(?VariantRecipeRevision $revision): array
    {
        $snapshot = $revision?->items_snapshot;

        if (! is_array($snapshot)) {
            return [];
        }

        return array_values(array_filter($snapshot, 'is_array'));
    }

    /**
     * Composition diff keyed by raw_material_id. Quantities compare
     * normalized, so "10" and "10.0000" are the same line.
     *
     * @param  list<array<string, mixed>>  $previous
     * @param  list<array<string, mixed>>  $current
     * @return array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>}
     */
    private function diff(array $previous, array $current): array
    {
        $before = $this->indexByMaterial($previous);
        $after = $this->indexByMaterial($current);

        ksort($before);
        ksort($after);

        $added = [];
        $removed = [];
        $changed = [];

        foreach ($after as $materialId => $item) {
            $old = $before[$materialId] ?? null;

            if ($old === null) {
                $added[] = $this->line($item);

                continue;
            }

            if ($this->sameLine($old, $item)) {
                continue;
            }

            $changed[] = [
                ...$this->line($item),
                'previous_unit_id' => (int) $old['unit_id'],
                'previous_net_qty' => (string) $old['net_qty'],
            ];
        }

        foreach ($before as $materialId => $item) {
            if (! isset($after[$materialId])) {
                $removed[] = $this->line($item);
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{raw_material_id: int, unit_id: int, net_qty: string}
     */
    private function line(array $item): array
    {
        return [
            'raw_material_id' => (int) $item['raw_material_id'],
            'unit_id' => (int) $item['unit_id'],
            'net_qty' => (string) $item['net_qty'],
        ];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function sameLine(array $old, array $new): bool
    {
        return (int) $old['unit_id'] === (int) $new['unit_id']
            && BcMath::normalize((string) $old['net_qty']) === BcMath::normalize((string) $new['net_qty']);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function indexByMaterial(array $items): array
    {
        $indexed = [];

        foreach ($items as $item) {
            if (! isset($item['raw_material_id'])) {
                continue;
            }

            $indexed[(int) $item['raw_material_id']] = $item;
        }

        return $indexed;
    }
}
