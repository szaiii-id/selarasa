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

describe('Raw material index query validation', function () {
    it('rejects search longer than 255 characters', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials?search='.str_repeat('a', 256))
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['search']);
    });

    it('rejects a malformed category_id filter', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials?category_id=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['category_id']);
    });

    it('rejects malformed boolean filters', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials?is_active=maybe')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['is_active']);

        $this->getJson('/api/v1/backoffice/inventory/materials?is_low_stock=maybe')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['is_low_stock']);

        $this->getJson('/api/v1/backoffice/inventory/materials?is_out_of_stock=maybe')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['is_out_of_stock']);
    });

    it('rejects a malformed page parameter', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials?page=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['page']);
    });

    it('ignores unknown query parameters', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials?unknown_filter=anything')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);
    });

    it('accepts valid filter values', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials?is_active=true&is_low_stock=false&search=beras')
            ->assertOk();
    });
});
