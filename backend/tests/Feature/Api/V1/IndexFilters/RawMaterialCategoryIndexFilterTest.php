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

describe('Raw material category index query validation', function () {
    it('rejects keyword longer than 255 characters', function () {
        $this->getJson('/api/v1/backoffice/inventory/categories?keyword='.str_repeat('a', 256))
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['keyword']);
    });

    it('rejects an invalid all parameter', function () {
        $this->getJson('/api/v1/backoffice/inventory/categories?all=maybe')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['all']);
    });

    it('rejects a malformed page parameter', function () {
        $this->getJson('/api/v1/backoffice/inventory/categories?page=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['page']);
    });

    it('ignores unknown query parameters', function () {
        $this->getJson('/api/v1/backoffice/inventory/categories?unknown_filter=anything')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);
    });

    it('accepts all=false and paginates', function () {
        $this->getJson('/api/v1/backoffice/inventory/categories?all=false')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);
    });
});
