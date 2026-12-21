<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ModifierInUseException;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * Cross-module protection for modifier groups, options and recipe rules.
 *
 * Every write that could make an attached product's modifier configuration
 * invalid asks this guard first: deleting an attached group, shrinking a
 * group below a product's effective minimum, deactivating the last required
 * option, or adding recipe rules to a group used by a non-stock product.
 *
 * The payload is always the affected products (non-deleted, active or not),
 * never the variants: a modifier problem belongs to the product.
 *
 * Lock order follows the global writer contract:
 * modifier_groups -> modifier_options -> products -> product_variants ->
 * raw_materials -> units -> unit_conversions.
 * Callers already hold the group/option locks; this guard locks the affected
 * product rows in ascending id order before re-checking.
 */
final class ModifierUsageGuard
{
    public function assertGroupCanBeDeleted(ModifierGroup $group): void
    {
        $rows = $this->attachedRows($group->id);
        $this->lockProducts($rows);
        $rows = $this->attachedRows($group->id);

        if ($rows !== []) {
            throw ModifierInUseException::groupAttached($group->name, $this->payloads($rows));
        }
    }

    /**
     * Reverse guard for a group edit: the resulting selection settings must
     * stay valid for every attached product, and a required attached group
     * cannot be deactivated.
     */
    public function assertGroupUpdateIsValid(
        ModifierGroup $group,
        string $selectionType,
        int $minimum,
        int $maximum,
        bool $isActive,
    ): void {
        $rows = $this->attachedRows($group->id);
        $this->lockProducts($rows);
        $rows = $this->attachedRows($group->id);

        $activeOptions = ModifierOption::query()
            ->where('modifier_group_id', $group->id)
            ->where('is_active', true)
            ->count();

        $affected = [];

        foreach ($rows as $row) {
            $effectiveMin = $row['min_select_override'] !== null ? (int) $row['min_select_override'] : $minimum;
            $effectiveMax = $row['max_select_override'] !== null ? (int) $row['max_select_override'] : $maximum;

            $invalid = ($selectionType === 'single' && $effectiveMax > 1)
                || $effectiveMin > $effectiveMax
                || $effectiveMin > $activeOptions
                || (! $isActive && $effectiveMin >= 1);

            if ($invalid) {
                $affected[] = $this->payload($row);
            }
        }

        if ($affected !== []) {
            throw ModifierInUseException::groupUpdateBlocked($group->name, $affected);
        }
    }

    /**
     * Removing a live option must not take any attached product below its
     * effective minimum.
     */
    public function assertOptionCanBeRemoved(ModifierOption $option): void
    {
        if (! $option->is_active) {
            return;
        }

        $group = $option->modifierGroup;

        if (! $group instanceof ModifierGroup) {
            return;
        }

        $remaining = ModifierOption::query()
            ->where('modifier_group_id', $group->id)
            ->where('is_active', true)
            ->whereKeyNot($option->id)
            ->count();

        $rows = $this->attachedRows($group->id);
        $this->lockProducts($rows);
        $rows = $this->attachedRows($group->id);

        $affected = [];

        foreach ($rows as $row) {
            $effectiveMin = $row['min_select_override'] !== null
                ? (int) $row['min_select_override']
                : (int) $group->min_select;

            if ($effectiveMin > $remaining) {
                $affected[] = $this->payload($row);
            }
        }

        if ($affected !== []) {
            throw ModifierInUseException::optionBelowMinimum($option->name, $affected);
        }
    }

    /**
     * A group attached to a non-stock product may not carry recipe rules:
     * there is no stock to deduct.
     */
    public function assertRulesCanBeSaved(ModifierGroup $group, bool $hasRules): void
    {
        if (! $hasRules) {
            return;
        }

        $rows = $this->attachedRows($group->id);
        $this->lockProducts($rows);
        $rows = $this->attachedRows($group->id);

        $affected = [];

        foreach ($rows as $row) {
            if ($row['stock_mode'] === 'none') {
                $affected[] = $this->payload($row);
            }
        }

        if ($affected !== []) {
            throw ModifierInUseException::rulesOnNonStockProduct($group->name, $affected);
        }
    }

    /**
     * Live attachments of one group with the product data the guards need.
     *
     * @return list<array{product_id: int, product_name: string, stock_mode: string, min_select_override: mixed, max_select_override: mixed}>
     */
    private function attachedRows(int $groupId): array
    {
        return DB::table('product_modifier_groups')
            ->join('products', 'products.id', '=', 'product_modifier_groups.product_id')
            ->where('product_modifier_groups.modifier_group_id', $groupId)
            ->whereNull('products.deleted_at')
            ->orderBy('products.id')
            ->get([
                'products.id as product_id',
                'products.name as product_name',
                'products.stock_mode',
                'product_modifier_groups.min_select_override',
                'product_modifier_groups.max_select_override',
            ])
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function lockProducts(array $rows): void
    {
        $ids = array_map(static fn (array $row): int => (int) $row['product_id'], $rows);
        $ids = array_values(array_unique($ids));
        sort($ids);

        if ($ids === []) {
            return;
        }

        Product::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{product_id: int, product_name: string, stock_mode: string}
     */
    private function payload(array $row): array
    {
        return [
            'product_id' => (int) $row['product_id'],
            'product_name' => (string) $row['product_name'],
            'stock_mode' => (string) $row['stock_mode'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{product_id: int, product_name: string, stock_mode: string}>
     */
    private function payloads(array $rows): array
    {
        return array_map(fn (array $row): array => $this->payload($row), $rows);
    }
}
