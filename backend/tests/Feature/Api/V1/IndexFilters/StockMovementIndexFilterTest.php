<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_filter_test',
    ]);

    Sanctum::actingAs($this->admin);
});

describe('Stock movement index query validation', function () {
    it('rejects a malformed page parameter', function () {
        $this->getJson('/api/v1/backoffice/inventory/movements?page=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['page']);
    });

    it('rejects an unknown movement_type filter', function () {
        $this->getJson('/api/v1/backoffice/inventory/movements?movement_type=INVALID')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['movement_type']);
    });

    it('rejects a malformed user_id filter', function () {
        $this->getJson('/api/v1/backoffice/inventory/movements?user_id=not-a-uuid')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['user_id']);
    });

    it('ignores unknown query parameters', function () {
        $this->getJson('/api/v1/backoffice/inventory/movements?unknown_filter=anything')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);
    });

    it('accepts valid filter values', function () {
        $this->getJson('/api/v1/backoffice/inventory/movements?movement_type=IN&start_date=2026-01-01&end_date=2026-12-31')
            ->assertOk();
    });
});
