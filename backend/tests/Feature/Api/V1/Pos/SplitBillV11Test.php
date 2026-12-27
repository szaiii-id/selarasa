<?php

declare(strict_types=1);

use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\OutletDiningSetting;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use App\Services\Report\BomVarianceReportService;
use App\Services\Report\ReportDateRangeResolver;
use App\Services\Report\ReportQueryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();
    $this->cashier->update(['pin_code' => Hash::make('123456')]);
    $this->manager->update(['pin_code' => Hash::make('123456')]);
    $this->admin->update(['pin_code' => Hash::make('123456')]);
    OutletDiningSetting::query()->where('outlet_id', $this->outlet->id)->update([
        'allow_hold_without_table' => true,
    ]);

    $area = DiningArea::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->tableA = DiningTable::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'V11A',
    ]);
    $this->tableB = DiningTable::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'V11B',
    ]);

    $this->openBills = app(OpenBillService::class);
    $this->settleService = app(OpenBillSettleService::class);
    $this->base = '/api/v1/pos/open-bills';
    $this->key = fn (): string => (string) Str::uuid();

    $this->open = fn (?int $tableId = null, ?string $guest = null): OpenBill => $this->openBills->open(
        $this->cashierShift,
        ['channel_id' => $this->channel->id, 'dining_table_id' => $tableId, 'guest_label' => $guest],
        $this->cashier,
    );
    $this->addItem = fn (OpenBill $bill, int $quantity = 1): OpenBillItem => $this->openBills->addItem(
        $this->cashierShift->fresh(),
        $bill->fresh(),
        [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => $quantity,
            'selected_option_ids' => [],
        ],
        $this->cashier,
    );
    $this->fire = fn (OpenBill $bill): array => $this->openBills->fire(
        $this->cashierShift->fresh(),
        $bill->fresh(),
        $bill->fresh()->version,
        ($this->key)(),
        $this->cashier,
    );
    $this->makeBill = function (int $tableId, int $quantity = 3): OpenBill {
        $bill = ($this->open)($tableId, 'Tamu v1.1');
        ($this->addItem)($bill->fresh(), $quantity);
        ($this->fire)($bill->fresh());

        return $bill->fresh();
    };
    $this->splitRequest = function (int $billId, array $payload, ?User $actor = null) {
        Sanctum::actingAs($actor ?? $this->cashier);

        return $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$billId}/split", $payload);
    };
    $this->settleBill = function (OpenBill $bill, ?User $actor = null): Order {
        $fresh = $bill->fresh();
        $grand = $this->openBills->quote($fresh, $this->outlet->id)->grandTotal;
        $user = $actor ?? $this->cashier;

        return $this->settleService->settle(
            $this->cashierShift->fresh(),
            $fresh,
            $fresh->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
            ($this->key)(),
            $user,
        );
    };
});

function v11FiredItems(OpenBill $bill): Collection
{
    return OpenBillItem::query()
        ->where('open_bill_id', $bill->id)
        ->where('status', OpenBillItem::STATUS_FIRED)
        ->orderBy('id')
        ->get();
}

function v11FiredMaterials(OpenBill $bill): Collection
{
    return OpenBillItemMaterial::query()
        ->whereIn('open_bill_item_id', OpenBillItem::query()->where('open_bill_id', $bill->id)->pluck('id'))
        ->whereNull('released_at')
        ->orderBy('id')
        ->get();
}

describe('split bill v1.1', function () {

    it('splits a single-line quantity 3 into a moved 1 and remaining 2 with conserved reservations', function () {
        $bill = ($this->makeBill)($this->tableA->id, 3);
        $originalGrand = $this->openBills->quote($bill, $this->outlet->id)->grandTotal;
        $original = v11FiredItems($bill)->firstOrFail();
        $originalReserved = v11FiredMaterials($bill)->sum(fn ($row) => (float) $row->reserved_qty);
        $mainReservedBefore = (float) v11FiredMaterials($bill)
            ->where('raw_material_id', $this->material->id)
            ->sum(fn ($row) => (float) $row->reserved_qty);

        expect($mainReservedBefore)->toBeFloat()->toEqualWithDelta(30.0, 0.001);

        // A tiny material reservation must stay on the remainder, never violate reserved_qty > 0.
        $tinyMaterial = RawMaterial::factory()->create([
            'category_id' => $this->material->category_id,
            'base_unit_id' => $this->unit->id,
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $tinyMaterial->id,
            'stock_qty' => '1',
            'minimum_stock' => '0',
            'wac_unit_cost' => '1000',
            'inventory_value' => '1000',
            'needs_cost_baseline' => false,
        ]);
        OpenBillItemMaterial::query()->create([
            'open_bill_item_id' => $original->id,
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $tinyMaterial->id,
            'reserved_qty' => '0.0001',
            'released_at' => null,
            'release_reason' => null,
        ]);
        $originalReserved += 0.0001;

        $response = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'items' => [['open_bill_item_id' => $original->id, 'qty' => 1]],
        ])->assertCreated();

        $sourceId = (int) $response->json('data.source_bill.id');
        $childId = (int) $response->json('data.child_bill.id');
        $source = OpenBill::query()->findOrFail($sourceId);
        $child = OpenBill::query()->findOrFail($childId);

        expect((string) OpenBillItem::query()->findOrFail($original->id)->status)->toBe(OpenBillItem::STATUS_SPLIT)
            ->and(v11FiredItems($source))->toHaveCount(1)
            ->and(v11FiredItems($source)->first()->quantity)->toBe(2)
            ->and(v11FiredItems($source)->first()->split_from_item_id)->toBe($original->id)
            ->and(v11FiredItems($child))->toHaveCount(1)
            ->and(v11FiredItems($child)->first()->quantity)->toBe(1)
            ->and(v11FiredItems($child)->first()->split_from_item_id)->toBe($original->id)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $original->id)->where('release_reason', 'item_split')->count())->toBe(2)
            ->and(v11FiredMaterials($source)->sum(fn ($row) => (float) $row->reserved_qty))->toBeFloat()->toEqualWithDelta($originalReserved * 2 / 3, 0.001)
            ->and(v11FiredMaterials($child)->sum(fn ($row) => (float) $row->reserved_qty))->toBeFloat()->toEqualWithDelta($originalReserved / 3, 0.001)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', v11FiredItems($source)->first()->id)->where('raw_material_id', $tinyMaterial->id)->value('reserved_qty'))
            ->toBe('0.0001');

        // Both resulting bills settle and total SALE_OUT equals the original consumption once.
        ($this->settleBill)($source);
        ($this->settleBill)($child);

        $mainSaleQty = StockMovement::query()
            ->where('movement_type', 'SALE_OUT')
            ->where('raw_material_id', $this->material->id)
            ->get()
            ->sum(fn ($movement) => (float) $movement->qty_delta);

        expect(Order::query()->count())->toBe(2)
            ->and($mainSaleQty)->toBeFloat()->toEqualWithDelta(-$mainReservedBefore, 0.001)
            ->and((float) Order::query()->sum('grand_total'))->toBeFloat()->toEqualWithDelta((float) $originalGrand, 0.001);
    });

    it('equal-splits into 20 shares with exact total conservation and single SALE_OUT on the last share', function () {
        $this->channelConfig->update([
            'tax_rate_percent' => '10.00',
            'service_charge_rate_percent' => '5.00',
            'service_charge_taxable' => true,
            'tax_inclusive' => false,
        ]);
        $bill2 = ($this->makeBill)($this->tableA->id, 2);
        $parentTotal2 = $this->openBills->quote($bill2, $this->outlet->id)->grandTotal;

        Sanctum::actingAs($this->cashier);
        $equal = $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$bill2->id}/equal-split", [
                'expected_version' => $bill2->version,
                'parts' => 20,
            ])->assertCreated();

        $parent = OpenBill::query()->findOrFail($bill2->id);
        $shares = OpenBill::query()->where('equal_split_parent_bill_id', $parent->id)->orderBy('equal_split_index')->get();

        expect($parent->status)->toBe(OpenBill::STATUS_SPLIT)
            ->and($shares)->toHaveCount(20)
            ->and($shares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_grand_total))->toBeFloat()->toEqualWithDelta((float) $parentTotal2, 0.001);

        $grans = $shares->pluck('equal_split_allocated_grand_total')->map(fn ($v) => (float) $v)->all();
        expect(max($grans) - min($grans))->toBeLessThanOrEqual(0.01);

        // Share cannot be modified/merged/split again/cancelled partially later.
        $share = $shares->first();
        $add = fn () => $this->openBills->addItem(
            $this->cashierShift->fresh(),
            $share,
            ['expected_version' => $share->version, 'variant_id' => $this->variant->id, 'quantity' => 1, 'selected_option_ids' => []],
            $this->cashier,
        );
        expect($add)->toThrow(OpenBillConflictException::class);

        // Settle all shares; SALE_OUT happens exactly once when last share settles.
        foreach ($shares as $index => $share) {
            ($this->settleBill)($share);
            if ($index < 19) {
                expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0);
            }
        }

        $saleOut = StockMovement::query()->where('movement_type', 'SALE_OUT')->sole();

        expect(Order::query()->count())->toBe(20)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            // Bonus PR #72: the canonical SALE_OUT quantity must equal 2 x the
            // recipe net quantity (10 base units per item, quantity 2).
            ->and((string) $saleOut->qty_delta)->toBe('-20.0000')
            ->and((float) Order::query()->sum('grand_total'))->toBeFloat()->toEqualWithDelta((float) $parentTotal2, 0.01)
            ->and(OpenBillGroup::query()->findOrFail($parent->split_group_id)->closed_at)->not->toBeNull();
    });

    it('rejects cancelling a share after another share is settled and cancels all shares atomically before settlement', function () {
        $bill = ($this->makeBill)($this->tableA->id, 1);
        Sanctum::actingAs($this->cashier);
        $equal = $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$bill->id}/equal-split", [
                'expected_version' => $bill->version,
                'parts' => 2,
            ])->assertCreated();
        $shares = OpenBill::query()->where('equal_split_parent_bill_id', $bill->id)->orderBy('equal_split_index')->get();

        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$shares[0]->id}/cancel", [
                'expected_version' => $shares[0]->version,
                'reason' => 'batal semua share',
                'approval_username' => $this->manager->username,
                'approval_pin' => '123456',
            ])->assertOk();

        expect(OpenBill::query()->where('equal_split_parent_bill_id', $bill->id)->where('status', OpenBill::STATUS_CANCELLED)->count())->toBe(2)
            ->and(OpenBillItemMaterial::query()->whereIn('open_bill_item_id', OpenBillItem::query()->where('open_bill_id', $bill->id)->pluck('id'))->where('release_reason', 'bill_cancelled')->count())->toBeGreaterThan(0);

        Sanctum::actingAs($this->cashier);
        $bill2 = ($this->makeBill)($this->tableB->id, 1);
        $equal2 = $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$bill2->id}/equal-split", [
                'expected_version' => $bill2->version,
                'parts' => 2,
            ])->assertCreated();
        $shares2 = OpenBill::query()->where('equal_split_parent_bill_id', $bill2->id)->orderBy('equal_split_index')->get();
        ($this->settleBill)($shares2[0]);

        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$shares2[1]->id}/cancel", [
                'expected_version' => $shares2[1]->version,
                'reason' => 'batal sisa share',
                'approval_username' => $this->manager->username,
                'approval_pin' => '123456',
            ])->assertStatus(409)
            ->assertJsonPath('code', 'equal_split_partially_settled');
    });

    it('requires reason and supervisor PIN when equal-splitting a printed bill as cashier', function () {
        $bill = ($this->makeBill)($this->tableA->id, 1);
        $printed = $this->openBills->printProforma(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $this->cashier,
        );

        Sanctum::actingAs($this->cashier);
        $post = fn (array $payload) => $this->withHeaders([
            'Idempotency-Key' => ($this->key)(),
        ])->postJson("{$this->base}/{$printed->id}/equal-split", $payload);

        $post([
            'expected_version' => $printed->version,
            'parts' => 2,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $post([
            'expected_version' => $printed->version,
            'parts' => 2,
            'reason' => 'Bagi rata tamu',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'supervisor_approval_required');

        $post([
            'expected_version' => $printed->version,
            'parts' => 2,
            'reason' => 'Bagi rata tamu',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertCreated();

        expect(OpenBill::query()->where('equal_split_parent_bill_id', $printed->id)->count())->toBe(2);
    });

    it('moves all open bills in a split group and keeps terminal siblings historical', function () {
        $bill = ($this->open)($this->tableA->id, 'Tamu v1.1');
        for ($i = 0; $i < 3; $i++) {
            ($this->addItem)($bill->fresh(), 1);
        }
        ($this->fire)($bill->fresh());
        $bill = $bill->fresh();
        $items = v11FiredItems($bill);
        $split1 = ($this->splitRequest)($bill->id, ['expected_version' => $bill->version, 'item_ids' => [$items[0]->id]])->assertCreated();
        $child1 = OpenBill::query()->findOrFail((int) $split1->json('data.child_bill.id'));
        $source = OpenBill::query()->findOrFail($bill->id);
        $split2 = ($this->splitRequest)($source->id, ['expected_version' => $source->version, 'item_ids' => [v11FiredItems($source)->first()->id]])->assertCreated();
        $child2 = OpenBill::query()->findOrFail((int) $split2->json('data.child_bill.id'));
        $source = OpenBill::query()->findOrFail($bill->id);
        $group = OpenBillGroup::query()->findOrFail($source->split_group_id);

        // Cancel child1 => terminal sibling stays on historical table.
        Sanctum::actingAs($this->cashier);
        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$child1->id}/cancel", [
                'expected_version' => $child1->version,
                'reason' => 'batal satu bill',
                'approval_username' => $this->manager->username,
                'approval_pin' => '123456',
            ])->assertOk();

        $group->refresh();
        $move = $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$source->id}/move-group", [
                'expected_group_version' => $group->version,
                'expected_bill_version' => $source->version,
                'target_dining_table_id' => $this->tableB->id,
            ])->assertOk();

        expect((int) OpenBillGroup::query()->findOrFail($group->id)->dining_table_id)->toBe($this->tableB->id)
            ->and((int) OpenBill::query()->findOrFail($source->id)->dining_table_id)->toBe($this->tableB->id)
            ->and((int) OpenBill::query()->findOrFail($child2->id)->dining_table_id)->toBe($this->tableB->id)
            ->and((int) OpenBill::query()->findOrFail($child1->id)->dining_table_id)->toBe($this->tableA->id)
            ->and(OpenBillEvent::query()->where('event_type', OpenBillEvent::TABLE_MOVED)->count())->toBe(2);
    });

    it('allocates exclusive and inclusive equal splits in integer rupiah with balanced components', function () {
        $this->channelConfig->update([
            'commission_percent' => '5.00',
            'tax_rate_percent' => '10.00',
            'service_charge_rate_percent' => '6.00',
            'service_charge_taxable' => true,
            'tax_inclusive' => false,
        ]);

        $exclusive = ($this->makeBill)($this->tableA->id, 1);
        $exclusivePricing = $this->openBills->quote($exclusive, $this->outlet->id);
        Sanctum::actingAs($this->cashier);
        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$exclusive->id}/equal-split", [
                'expected_version' => $exclusive->version,
                'parts' => 3,
            ])->assertCreated();

        $exclusiveShares = OpenBill::query()
            ->where('equal_split_parent_bill_id', $exclusive->id)
            ->orderBy('equal_split_index')
            ->get();

        expect($exclusiveShares)->toHaveCount(3)
            ->and($exclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_subtotal))
            ->toBeFloat()->toEqualWithDelta((float) $exclusivePricing->subtotalAmount, 0.001)
            ->and($exclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_service_charge))
            ->toBeFloat()->toEqualWithDelta((float) $exclusivePricing->serviceChargeAmount, 0.001)
            ->and($exclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_item_tax))
            ->toBeFloat()->toEqualWithDelta((float) $exclusivePricing->itemTaxAmount, 0.001)
            ->and($exclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_service_charge_tax))
            ->toBeFloat()->toEqualWithDelta((float) $exclusivePricing->serviceChargeTaxAmount, 0.001)
            ->and($exclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_grand_total))
            ->toBeFloat()->toEqualWithDelta((float) $exclusivePricing->grandTotal, 0.001)
            ->and($exclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_rounding))
            ->toBeFloat()->toEqualWithDelta(0.0, 0.001);

        $exclusiveGrands = $exclusiveShares->map(fn (OpenBill $share) => (int) round((float) $share->equal_split_allocated_grand_total * 100))->all();
        expect(max($exclusiveGrands) - min($exclusiveGrands))->toBeLessThanOrEqual(1)
            ->and($exclusiveGrands)->toBe([
                (int) floor((float) $exclusivePricing->grandTotal * 100 / 3),
                (int) floor((float) $exclusivePricing->grandTotal * 100 / 3) + 1,
                (int) floor((float) $exclusivePricing->grandTotal * 100 / 3) + 1,
            ]);

        foreach ($exclusiveShares as $share) {
            expect(bccomp(
                (string) $share->equal_split_allocated_grand_total,
                bcadd(
                    bcadd(
                        bcadd((string) $share->equal_split_allocated_subtotal, (string) $share->equal_split_allocated_service_charge, 2),
                        (string) $share->equal_split_allocated_item_tax,
                        2,
                    ),
                    bcadd((string) $share->equal_split_allocated_service_charge_tax, (string) $share->equal_split_allocated_rounding, 2),
                    2,
                ),
                2,
            ))->toBe(0);
        }

        $this->channelConfig->update([
            'tax_inclusive' => true,
            'tax_rate_percent' => '11.00',
            'service_charge_rate_percent' => '7.00',
        ]);

        $inclusive = ($this->makeBill)($this->tableB->id, 1);
        $inclusivePricing = $this->openBills->quote($inclusive, $this->outlet->id);

        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$inclusive->id}/equal-split", [
                'expected_version' => $inclusive->version,
                'parts' => 3,
            ])->assertCreated();

        $inclusiveShares = OpenBill::query()
            ->where('equal_split_parent_bill_id', $inclusive->id)
            ->orderBy('equal_split_index')
            ->get();

        expect($inclusiveShares)->toHaveCount(3)
            ->and($inclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_grand_total))
            ->toBeFloat()->toEqualWithDelta((float) $inclusivePricing->grandTotal, 0.001)
            ->and($inclusiveShares->sum(fn (OpenBill $share) => (float) $share->equal_split_allocated_item_tax))
            ->toBeFloat()->toEqualWithDelta((float) $inclusivePricing->itemTaxAmount, 0.001);
        $inclusiveGrands = $inclusiveShares->map(fn (OpenBill $share) => (int) round((float) $share->equal_split_allocated_grand_total * 100))->all();
        expect(max($inclusiveGrands) - min($inclusiveGrands))->toBeLessThanOrEqual(1);

        foreach ($inclusiveShares as $share) {
            $shareNet = bcadd(
                bcadd((string) $share->equal_split_allocated_subtotal, (string) $share->equal_split_allocated_service_charge, 2),
                (string) $share->equal_split_allocated_service_charge_tax,
                2,
            );
            expect(bccomp(
                (string) $share->equal_split_allocated_grand_total,
                bcadd($shareNet, (string) $share->equal_split_allocated_rounding, 2),
                2,
            ))->toBe(0);
        }

        foreach ($inclusiveShares as $share) {
            $order = ($this->settleBill)($share);
            expect($order->grand_total)->toBe($share->equal_split_allocated_grand_total)
                ->and($order->subtotal_amount)->toBe($share->equal_split_allocated_subtotal)
                ->and($order->item_tax_amount)->toBe($share->equal_split_allocated_item_tax);
        }
        expect((float) Order::query()->where('outlet_id', $this->outlet->id)->sum('grand_total'))
            ->toBeFloat()->toEqualWithDelta((float) $inclusivePricing->grandTotal, 0.001);
    });

    it('blocks mutating, voiding, merging and re-splitting equal split shares', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        Sanctum::actingAs($this->cashier);
        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$bill->id}/equal-split", [
                'expected_version' => $bill->version,
                'parts' => 2,
            ])->assertCreated();
        $this->flushHeaders();

        $shares = OpenBill::query()->where('equal_split_parent_bill_id', $bill->id)->orderBy('equal_split_index')->get();
        $share = $shares->first();
        $other = $shares->last();

        $post = fn (string $path, array $payload) => $this->withHeaders([
            'Idempotency-Key' => ($this->key)(),
        ])->postJson("{$this->base}/{$path}", $payload);

        $post("{$share->id}/items", [
            'expected_version' => $share->version,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertStatus(409)->assertJsonPath('code', 'cannot_modify_equal_split_share');

        $post("{$share->id}/rounds/fire", [
            'expected_version' => $share->version,
        ])->assertStatus(409)->assertJsonPath('code', 'cannot_modify_equal_split_share');

        $post("{$share->id}/move-table", [
            'expected_version' => $share->version,
            'target_dining_table_id' => $this->tableB->id,
        ])->assertStatus(409)->assertJsonPath('code', 'cannot_modify_equal_split_share');

        $post("{$share->id}/split", [
            'expected_version' => $share->version,
            'item_ids' => [1],
        ])->assertStatus(409)->assertJsonPath('code', 'cannot_modify_equal_split_share');

        $post("{$share->id}/equal-split", [
            'expected_version' => $share->version,
            'parts' => 2,
        ])->assertStatus(409)->assertJsonPath('code', 'cannot_modify_equal_split_share');

        $post("{$share->id}/merge", [
            'expected_version' => $share->version,
            'source_bill_id' => $other->id,
            'source_expected_version' => $other->version,
        ])->assertStatus(409)->assertJsonPath('code', 'cannot_modify_equal_split_share');

        // A parent bill with fired items cannot be split/equal-split after shares exist.
        $post("{$bill->id}/split", [
            'expected_version' => $bill->fresh()->version,
            'item_ids' => [v11FiredItems($bill)->first()->id],
        ])->assertStatus(409)->assertJsonPath('code', 'open_bill_not_open');
    });

    it('reports equal split products and BOM once from canonical parent items and excludes synthetic shares', function () {
        // A regular order line id 1 must not collide with open_bill_item id 1
        // when both are combined for BOM theoretical usage.
        $this->checkoutOrder();
        $bill = ($this->makeBill)($this->tableA->id, 2);
        Sanctum::actingAs($this->cashier);
        $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$bill->id}/equal-split", [
                'expected_version' => $bill->version,
                'parts' => 2,
            ])->assertCreated();
        $shares = OpenBill::query()->where('equal_split_parent_bill_id', $bill->id)->orderBy('equal_split_index')->get();

        foreach ($shares as $share) {
            ($this->settleBill)($share);
        }

        $reports = app(ReportQueryService::class);
        $range = app(ReportDateRangeResolver::class)->resolve(
            ['preset' => 'today'],
            $this->outlet,
        );
        $products = $reports->products($range, $this->outlet, ['per_page' => 20])->items();
        $row = collect($products)->firstWhere('group_id', $this->variant->id);

        $bom = app(BomVarianceReportService::class)->variance(
            $range,
            $this->outlet,
            ['per_page' => 100],
            false,
        );
        $materialRow = collect($bom['data'])->firstWhere('raw_material_id', $this->material->id);

        expect($row)->not->toBeNull()
            ->and($row['quantity'])->toBe(3)
            ->and(collect($products)->pluck('product_name')->contains(fn ($name) => str_contains((string) $name, 'Equal Split')))->toBeFalse()
            ->and($materialRow)->not->toBeNull()
            ->and((float) $materialRow['theoretical_qty'])->toBeFloat()->toEqualWithDelta(30.0, 0.001);
    });
});
