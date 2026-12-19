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

describe('Cashier shift index query validation', function () {
    it('rejects an unknown status filter', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?status=archived')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['status']);
    });

    it('rejects a malformed user_id filter', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?user_id=not-a-uuid')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['user_id']);
    });

    it('rejects a malformed date filter', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?date=2024/01/01')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['date']);
    });

    it('rejects a malformed date range', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?date_from=2024/01/01&date_to=not-a-date')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['date_from', 'date_to']);
    });

    it('rejects a reversed date range', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?date_from=2024-12-31&date_to=2024-01-01')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['date_to']);
    });

    it('rejects a malformed page parameter', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?page=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['page']);
    });

    it('ignores unknown query parameters', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?unknown_filter=anything')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);
    });

    it('accepts valid status and date filters', function () {
        $this->getJson('/api/v1/backoffice/cashier-shifts?status=open&date_from=2026-06-01&date_to=2026-06-30')
            ->assertOk();
    });
});
