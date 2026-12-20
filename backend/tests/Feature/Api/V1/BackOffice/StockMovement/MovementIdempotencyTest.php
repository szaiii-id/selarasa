<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_idempotency',
    ]);

    $this->material = RawMaterial::factory()->create([
        'category_id' => RawMaterialCategory::factory()->create()->id,
        'unit' => 'kg',
        'current_stock' => '10',
    ]);

    seedOutletBalance($this->material, '10', '0');

    Sanctum::actingAs($this->admin);

    $this->payload = [
        'raw_material_id' => $this->material->id,
        'movement_type' => 'IN',
        'quantity' => '5',
        'reason' => 'Restock idempotent',
    ];
});

describe('movement idempotency', function () {

    it('replays the original response for the same key and payload', function () {
        $first = $this->withHeader('Idempotency-Key', 'move-key-1')
            ->postJson('/api/v1/backoffice/inventory/movements', $this->payload)
            ->assertStatus(Response::HTTP_CREATED);

        $second = $this->withHeader('Idempotency-Key', 'move-key-1')
            ->postJson('/api/v1/backoffice/inventory/movements', $this->payload)
            ->assertStatus(Response::HTTP_CREATED)
            ->assertHeader('Idempotent-Replay', 'true');

        expect($second->json('data.id'))->toBe($first->json('data.id'))
            ->and(StockMovement::query()->count())->toBe(1)
            ->and($this->material->fresh()->current_stock)->toBe('15.0000');
    });

    it('rejects the same key with a different payload', function () {
        $this->withHeader('Idempotency-Key', 'move-key-2')
            ->postJson('/api/v1/backoffice/inventory/movements', $this->payload)
            ->assertStatus(Response::HTTP_CREATED);

        $this->withHeader('Idempotency-Key', 'move-key-2')
            ->postJson('/api/v1/backoffice/inventory/movements', [
                ...$this->payload,
                'quantity' => '6',
            ])
            ->assertStatus(Response::HTTP_CONFLICT);

        expect(StockMovement::query()->count())->toBe(1)
            ->and($this->material->fresh()->current_stock)->toBe('15.0000');
    });

    it('creates a new movement for every request when no key is sent', function () {
        $this->postJson('/api/v1/backoffice/inventory/movements', $this->payload)
            ->assertStatus(Response::HTTP_CREATED)
            ->assertHeaderMissing('Idempotent-Replay');

        $this->postJson('/api/v1/backoffice/inventory/movements', $this->payload)
            ->assertStatus(Response::HTTP_CREATED);

        expect(StockMovement::query()->count())->toBe(2)
            ->and($this->material->fresh()->current_stock)->toBe('20.0000');
    });

    it('rejects an overlong idempotency key', function () {
        $this->withHeader('Idempotency-Key', str_repeat('a', 101))
            ->postJson('/api/v1/backoffice/inventory/movements', $this->payload)
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['idempotency_key']);

        expect(StockMovement::query()->count())->toBe(0);
    });
});
