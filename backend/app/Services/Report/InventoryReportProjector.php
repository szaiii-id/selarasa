<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Support\BcMath;
use App\Support\ReportMath;
use Carbon\CarbonImmutable;

/**
 * Explicit JSON/CSV projections for inventory report rows (DL-INVREP-04).
 *
 * Admin/manager receive quantity and valuation fields; inventory projections
 * are built from a separate key set so no financial key ever reaches the
 * response.
 */
final class InventoryReportProjector
{
    public static function qty(mixed $value): string
    {
        return BcMath::round((string) ($value ?? '0'), BcMath::STORAGE_SCALE);
    }

    public static function nullableQty(mixed $value): ?string
    {
        return $value === null ? null : self::qty($value);
    }

    public static function money(mixed $value): string
    {
        return ReportMath::money($value === null ? '0' : (string) $value);
    }

    public static function nullableMoney(mixed $value): ?string
    {
        return $value === null ? null : ReportMath::money((string) $value);
    }

    public static function isUnvalued(object $row): bool
    {
        if ($row->cost_source === null || $row->cost_source === 'legacy_unvalued') {
            return true;
        }

        return $row->value_delta === null || $row->unit_cost_snapshot === null;
    }

    public static function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toIso8601String();
    }

    public static function localDateTime(?string $value, string $timezone): ?string
    {
        return $value === null
            ? null
            : CarbonImmutable::parse($value, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    public static function localDate(?string $value, string $timezone): ?string
    {
        return $value === null
            ? null
            : CarbonImmutable::parse($value, 'UTC')->setTimezone($timezone)->format('Y-m-d');
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryRow(object $row, bool $withValues): array
    {
        $out = [
            'raw_material_id' => (int) $row->raw_material_id,
            'sku' => $row->sku,
            'name' => $row->name,
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'category_name' => $row->category_name,
            'base_unit_code' => $row->base_unit_code,
            'opening_qty' => self::qty($row->opening_qty),
            'inbound_qty' => self::qty($row->inbound_qty),
            'sale_out_qty' => self::qty($row->sale_out_qty),
            'waste_out_qty' => self::qty($row->waste_out_qty),
            'manual_out_qty' => self::qty($row->manual_out_qty),
            'adjustment_qty' => self::qty($row->adjustment_qty),
            'reversal_qty' => self::qty($row->reversal_qty),
            'net_change_qty' => self::qty($row->net_change_qty),
            'closing_qty' => self::qty($row->closing_qty),
            'movement_count' => (int) $row->movement_count,
        ];

        if (! $withValues) {
            return $out;
        }

        $out['opening_value'] = self::nullableMoney($row->opening_value);
        $out['value_delta'] = self::nullableMoney($row->value_delta);
        $out['closing_value'] = self::nullableMoney($row->closing_value);
        $out['unvalued_movements_count'] = (int) $row->unvalued_movements_count;
        $out['has_legacy_unvalued'] = (int) $row->unvalued_movements_count > 0
            || (int) ($row->opening_unvalued ?? 0) === 1
            || (int) ($row->closing_unvalued ?? 0) === 1;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryTotals(object $row, bool $withValues): array
    {
        $out = [
            'material_count' => (int) $row->material_count,
            'movement_count' => (int) $row->movement_count,
            'opening_qty' => self::qty($row->opening_qty),
            'inbound_qty' => self::qty($row->inbound_qty),
            'sale_out_qty' => self::qty($row->sale_out_qty),
            'waste_out_qty' => self::qty($row->waste_out_qty),
            'manual_out_qty' => self::qty($row->manual_out_qty),
            'adjustment_qty' => self::qty($row->adjustment_qty),
            'reversal_qty' => self::qty($row->reversal_qty),
            'net_change_qty' => self::qty($row->net_change_qty),
            'closing_qty' => self::qty($row->closing_qty),
        ];

        if (! $withValues) {
            return $out;
        }

        $out['opening_value'] = self::nullableMoney($row->opening_value);
        $out['value_delta'] = self::nullableMoney($row->value_delta);
        $out['closing_value'] = self::nullableMoney($row->closing_value);
        $out['unvalued_movements_count'] = (int) $row->unvalued_movements_count;
        $out['has_legacy_unvalued'] = (int) $row->unvalued_movements_count > 0
            || (int) ($row->opening_unvalued_count ?? 0) > 0
            || (int) ($row->closing_unvalued_count ?? 0) > 0;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function adjustmentRow(object $row, bool $withValues, string $timezone): array
    {
        $delta = (string) $row->qty_delta;
        $direction = bccomp($delta, '0', BcMath::SCALE) > 0
            ? 'surplus'
            : (bccomp($delta, '0', BcMath::SCALE) < 0 ? 'deficit' : 'neutral');

        $out = [
            'id' => (int) $row->id,
            'raw_material_id' => (int) $row->raw_material_id,
            'sku' => $row->sku,
            'material_name' => $row->material_name,
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'category_name' => $row->category_name,
            'movement_type' => $row->movement_type,
            'qty_system' => self::qty($row->balance_before),
            'qty_actual' => self::qty($row->balance_after),
            'variance_qty' => self::qty($row->qty_delta),
            'direction' => $direction,
            'reason' => $row->reason,
            'reference_id' => $row->reference_id,
            'is_reversed' => (int) $row->is_reversed === 1,
            'reversed_by_movement_id' => $row->reversed_by_movement_id !== null ? (int) $row->reversed_by_movement_id : null,
            'user_id' => $row->user_id,
            'user_name' => $row->user_name,
            'approved_by' => $row->approver_id,
            'approver_name' => $row->approver_name,
            'user' => $row->user_id === null ? null : [
                'id' => $row->user_id,
                'name' => $row->user_name,
                'role' => $row->user_role,
            ],
            'approver' => $row->approver_id === null ? null : [
                'id' => $row->approver_id,
                'name' => $row->approver_name,
            ],
            'created_at' => self::iso($row->created_at),
            'created_at_local' => self::localDateTime($row->created_at, $timezone),
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, [
            'unit_cost_snapshot' => self::nullableQty($row->unit_cost_snapshot),
            'value_before' => self::nullableMoney($row->value_before),
            'value_delta' => self::nullableMoney($row->value_delta),
            'value_after' => self::nullableMoney($row->value_after),
            'gross_total_cost' => self::nullableMoney($row->gross_total_cost),
            'discount_amount' => self::nullableMoney($row->discount_amount),
            'allocated_extra_cost' => self::nullableMoney($row->allocated_extra_cost),
            'net_total_cost' => self::nullableMoney($row->net_total_cost),
            'wac_before' => self::nullableQty($row->wac_before),
            'wac_after' => self::nullableQty($row->wac_after),
            'cost_source' => $row->cost_source,
            'cost_input_mode' => $row->cost_input_mode,
            'is_unvalued' => self::isUnvalued($row),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function adjustmentTotals(object $row, bool $withValues): array
    {
        $out = [
            'adjustment_count' => (int) $row->adjustment_count,
            'surplus_count' => (int) $row->surplus_count,
            'deficit_count' => (int) $row->deficit_count,
            'total_surplus_qty' => self::qty($row->total_surplus_qty),
            'total_deficit_qty' => self::qty($row->total_deficit_qty),
            'net_variance_qty' => self::qty($row->net_variance_qty),
        ];

        if (! $withValues) {
            return $out;
        }

        $count = (int) $row->adjustment_count;
        $valuedCount = (int) $row->valued_movements_count;
        $valueDelta = $count > 0 && $valuedCount === 0
            ? null
            : self::money($row->valued_value_delta);

        return array_merge($out, [
            'value_delta' => $valueDelta,
            'unvalued_movements_count' => (int) $row->unvalued_movements_count,
            'has_legacy_unvalued' => (int) $row->unvalued_movements_count > 0,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function wasteRow(object $row, bool $withValues, string $timezone): array
    {
        $out = [
            'id' => (int) $row->id,
            'raw_material_id' => (int) $row->raw_material_id,
            'sku' => $row->sku,
            'material_name' => $row->material_name,
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'category_name' => $row->category_name,
            'movement_type' => $row->movement_type,
            'waste_qty' => self::qty($row->waste_qty),
            'reversed_qty' => self::qty($row->reversed_qty),
            'net_waste_qty' => self::qty($row->net_waste_qty),
            'is_reversed' => (int) $row->is_reversed === 1,
            'reversed_by_movement_id' => $row->reversed_by_movement_id !== null ? (int) $row->reversed_by_movement_id : null,
            'reason' => $row->reason,
            'reference_id' => $row->reference_id,
            'user_id' => $row->user_id,
            'user_name' => $row->user_name,
            'user' => $row->user_id === null ? null : [
                'id' => $row->user_id,
                'name' => $row->user_name,
                'role' => $row->user_role,
            ],
            'created_at' => self::iso($row->created_at),
            'created_at_local' => self::localDateTime($row->created_at, $timezone),
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, [
            'unit_cost_snapshot' => self::nullableQty($row->unit_cost_snapshot),
            'value_before' => self::nullableMoney($row->value_before),
            'value_delta' => self::nullableMoney($row->value_delta),
            'value_after' => self::nullableMoney($row->value_after),
            'cost_source' => $row->cost_source,
            'cost_input_mode' => $row->cost_input_mode,
            'is_unvalued' => self::isUnvalued($row),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function wasteKpis(object $row, bool $withValues): array
    {
        $netSaleOut = self::qty($row->net_sale_out_qty ?? '0');
        $netWaste = self::qty($row->net_waste_qty);
        $rate = bccomp($netSaleOut, '0', BcMath::SCALE) > 0
            ? ReportMath::percent($netWaste, $netSaleOut)
            : null;

        $out = [
            'waste_count' => (int) $row->waste_count,
            'reversed_count' => (int) $row->reversed_count,
            'gross_waste_qty' => self::qty($row->gross_waste_qty),
            'reversed_waste_qty' => self::qty($row->reversed_waste_qty),
            'net_waste_qty' => $netWaste,
            'net_sale_out_qty' => $netSaleOut,
            'waste_rate_percent' => $rate,
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, $this->wasteValueFields($row));
    }

    /**
     * @return array<string, mixed>
     */
    public function wasteDriverRow(object $row, bool $withValues): array
    {
        $out = [
            'raw_material_id' => (int) $row->raw_material_id,
            'sku' => $row->sku,
            'material_name' => $row->material_name,
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'category_name' => $row->category_name,
            'waste_count' => (int) $row->waste_count,
            'gross_waste_qty' => self::qty($row->gross_waste_qty),
            'reversed_waste_qty' => self::qty($row->reversed_waste_qty),
            'net_waste_qty' => self::qty($row->net_waste_qty),
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, $this->wasteValueFields($row));
    }

    /**
     * @return array<string, mixed>
     */
    public function wasteReasonRow(object $row, bool $withValues): array
    {
        $out = [
            'reason' => $row->reason,
            'waste_count' => (int) $row->waste_count,
            'gross_waste_qty' => self::qty($row->gross_waste_qty),
            'reversed_waste_qty' => self::qty($row->reversed_waste_qty),
            'net_waste_qty' => self::qty($row->net_waste_qty),
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, $this->wasteValueFields($row));
    }

    /**
     * @return array<string, mixed>
     */
    public function wasteTrendRow(object $row, bool $withValues): array
    {
        $netSaleOut = self::qty($row->net_sale_out_qty ?? '0');
        $netWaste = self::qty($row->net_waste_qty);
        $rate = bccomp($netSaleOut, '0', BcMath::SCALE) > 0
            ? ReportMath::percent($netWaste, $netSaleOut)
            : null;

        $out = [
            'date' => (string) $row->local_date,
            'label' => CarbonImmutable::parse((string) $row->local_date)->format('d M'),
            'gross_waste_qty' => self::qty($row->gross_waste_qty),
            'reversed_waste_qty' => self::qty($row->reversed_waste_qty),
            'net_waste_qty' => $netWaste,
            'net_sale_out_qty' => $netSaleOut,
            'waste_rate_percent' => $rate,
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, $this->wasteValueFields($row));
    }

    /**
     * @return array<string, mixed>
     */
    public function stockCardRow(object $row, bool $withValues, string $timezone): array
    {
        $out = [
            'id' => (int) $row->id,
            'created_at' => self::iso($row->created_at),
            'created_at_local' => self::localDateTime($row->created_at, $timezone),
            'movement_type' => $row->movement_type,
            'raw_material_id' => (int) $row->raw_material_id,
            'sku' => $row->sku,
            'material_name' => $row->material_name,
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'category_name' => $row->category_name,
            'qty_delta' => self::qty($row->qty_delta),
            'balance_before' => self::qty($row->balance_before),
            'balance_after' => self::qty($row->balance_after),
            'reason' => $row->reason,
            'reference_id' => $row->reference_id,
            'reference_movement_id' => $row->reference_movement_id !== null ? (int) $row->reference_movement_id : null,
            'is_reversal' => in_array($row->movement_type, ['REVERSAL', 'SALE_REVERSAL'], true),
            'reversed_by_movement_id' => $row->reversed_by_movement_id !== null ? (int) $row->reversed_by_movement_id : null,
            'user_id' => $row->user_id,
            'user_name' => $row->user_name,
            'user' => $row->user_id === null ? null : [
                'id' => $row->user_id,
                'name' => $row->user_name,
                'role' => $row->user_role,
            ],
        ];

        if (! $withValues) {
            return $out;
        }

        return array_merge($out, [
            'unit_cost_snapshot' => self::nullableQty($row->unit_cost_snapshot),
            'gross_total_cost' => self::nullableMoney($row->gross_total_cost),
            'discount_amount' => self::nullableMoney($row->discount_amount),
            'allocated_extra_cost' => self::nullableMoney($row->allocated_extra_cost),
            'net_total_cost' => self::nullableMoney($row->net_total_cost),
            'wac_before' => self::nullableQty($row->wac_before),
            'wac_after' => self::nullableQty($row->wac_after),
            'value_before' => self::nullableMoney($row->value_before),
            'value_delta' => self::nullableMoney($row->value_delta),
            'value_after' => self::nullableMoney($row->value_after),
            'cost_source' => $row->cost_source,
            'cost_input_mode' => $row->cost_input_mode,
            'is_unvalued' => self::isUnvalued($row),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function wasteValueFields(object $row): array
    {
        $unvalued = (int) ($row->unvalued_waste_count ?? 0) + (int) ($row->unvalued_reversal_count ?? 0);
        $relevant = (int) ($row->waste_count ?? 0) + (int) ($row->reversed_count ?? 0);
        $valued = (int) ($row->valued_waste_count ?? 0) + (int) ($row->valued_reversal_count ?? 0);

        $grossValue = self::money($row->gross_waste_value ?? '0');
        $reversedValue = self::money($row->reversed_waste_value ?? '0');
        $netValue = $relevant > 0 && $valued === 0
            ? null
            : self::money(bcsub($grossValue, $reversedValue, BcMath::SCALE));

        return [
            'gross_waste_value' => self::money($grossValue),
            'reversed_waste_value' => self::money($reversedValue),
            'net_waste_value' => $netValue,
            'unvalued_movements_count' => $unvalued,
            'has_legacy_unvalued' => $unvalued > 0,
        ];
    }
}
