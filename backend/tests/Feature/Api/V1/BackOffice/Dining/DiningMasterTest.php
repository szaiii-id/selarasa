<?php

use App\Enums\Role;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));

    $this->key = fn (): string => (string) Str::uuid();
});

describe('dining master data', function () {

    it('lets admin and manager create areas and tables, but denies inventory', function () {
        Sanctum::actingAs($this->admin);

        $area = $this->postJson('/api/v1/backoffice/dining-areas', ['name' => 'Indoor'])
            ->assertCreated()
            ->json('data');

        $table = $this->postJson('/api/v1/backoffice/dining-tables', [
            'dining_area_id' => $area['id'],
            'code' => 'A01',
            'name' => 'Meja A01',
            'capacity' => 4,
        ])->assertCreated()->json('data');

        $this->getJson('/api/v1/backoffice/dining-tables')->assertOk()->assertJsonPath('data.0.code', 'A01');

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/dining-areas')->assertForbidden();
        expect($table['capacity'])->toBe(4);
    });

    it('refuses to deactivate a table with an open bill', function () {
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $area = DiningArea::factory()->create(['outlet_id' => $outlet->id]);
        $table = DiningTable::factory()->create(['outlet_id' => $outlet->id, 'dining_area_id' => $area->id]);
        OpenBill::factory()->create(['dining_table_id' => $table->id, 'outlet_id' => $outlet->id]);

        Sanctum::actingAs($this->manager);

        $this->putJson("/api/v1/backoffice/dining-tables/{$table->id}", [
            'expected_version' => $table->version,
            'is_active' => false,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'table_has_open_bill');
    });

    it('refuses to deactivate an area with active tables', function () {
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $area = DiningArea::factory()->create(['outlet_id' => $outlet->id]);
        DiningTable::factory()->create(['outlet_id' => $outlet->id, 'dining_area_id' => $area->id]);

        Sanctum::actingAs($this->admin);

        $this->putJson("/api/v1/backoffice/dining-areas/{$area->id}", [
            'expected_version' => $area->version,
            'is_active' => false,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'area_has_active_tables');
    });
});

describe('dining settings', function () {

    it('lets managers read and only admins write', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/backoffice/dining/settings')->assertOk();

        $payload = [
            'expected_version' => 0,
            'enforce_stock_soft_check' => true,
            'require_pin_for_reprint' => true,
            'allow_hold_without_table' => false,
        ];

        $this->putJson('/api/v1/backoffice/dining/settings', $payload)->assertForbidden();

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/backoffice/dining/settings', $payload)
            ->assertOk()
            ->assertJsonPath('data.require_pin_for_reprint', true)
            ->assertJsonPath('data.version', 1);

        $this->putJson('/api/v1/backoffice/dining/settings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict');
    });
});

describe('open bill monitoring', function () {

    it('force cancels a stuck bill and releases its reservations', function () {
        $bill = OpenBill::factory()->create();
        $item = OpenBillItem::factory()->fired(1)->create(['open_bill_id' => $bill->id]);
        $material = OpenBillItemMaterial::factory()->create(['open_bill_item_id' => $item->id]);

        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/open-bills/{$bill->id}/force-cancel", [
                'expected_version' => $bill->version,
                'reason' => 'Kasir meninggalkan meja',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        expect($material->fresh()->release_reason)->toBe(OpenBillItemMaterial::RELEASE_BILL_FORCE_CANCELLED)
            ->and(OpenBill::query()->find($bill->id)->dining_table_id)->toBeNull()
            ->and(OpenBillEvent::query()->where('open_bill_id', $bill->id)->where('event_type', OpenBillEvent::BILL_FORCE_CANCELLED)->exists())->toBeTrue();
    });

    it('lists the audit events for admin and manager only', function () {
        $event = OpenBillEvent::factory()->create(['event_type' => OpenBillEvent::ITEM_VOIDED]);

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/backoffice/open-bill-events')->assertOk();

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/open-bill-events')->assertForbidden();

        expect($event->actor_user_id)->not->toBeNull();
    });
});
