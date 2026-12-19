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

describe('User index query validation', function () {
    it('rejects search longer than 255 characters', function () {
        $this->getJson('/api/v1/backoffice/users?search='.str_repeat('a', 256))
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['search']);
    });

    it('rejects an unknown role filter', function () {
        $this->getJson('/api/v1/backoffice/users?role=superadmin')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['role']);
    });

    it('rejects a malformed is_active filter', function () {
        $this->getJson('/api/v1/backoffice/users?is_active=maybe')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['is_active']);
    });

    it('rejects a malformed page parameter', function () {
        $this->getJson('/api/v1/backoffice/users?page=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['page']);
    });

    it('ignores unknown query parameters', function () {
        $this->getJson('/api/v1/backoffice/users?unknown_filter=anything')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);
    });

    it('accepts valid role and boolean-like filters', function () {
        $this->getJson('/api/v1/backoffice/users?role='.Role::Cashier->value.'&is_active=true')
            ->assertOk();
    });

    it('accepts a list of roles for multi-role filtering', function () {
        $this->getJson('/api/v1/backoffice/users?role[]='.Role::Admin->value.'&role[]='.Role::Cashier->value)
            ->assertOk();
    });
});
