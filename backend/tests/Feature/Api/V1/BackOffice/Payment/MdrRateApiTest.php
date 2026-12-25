<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\PaymentMdrRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->url = '/api/v1/backoffice/payments/mdr-rates';

    $this->payload = fn (array $overrides = []): array => array_merge([
        'provider' => 'midtrans',
        'payment_method' => 'qris',
        'min_amount' => '0.00',
        'max_amount' => '100000.00',
        'percent_rate' => '0.0000',
        'fixed_fee' => '0.00',
        'effective_from' => '2026-12-01T00:00:00Z',
        'effective_to' => null,
        'notes' => 'Tier 1',
    ], $overrides);
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('MDR rate access & RBAC', function () {

    it('denies cashier and inventory and lets manager read only', function () {
        foreach ([$this->cashier, $this->inventory] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($this->url)->assertForbidden();
            $this->postJson($this->url, ($this->payload)())->assertForbidden();
        }

        Sanctum::actingAs($this->manager);
        $this->getJson($this->url)->assertOk();
        $this->postJson($this->url, ($this->payload)())->assertForbidden();
    });

    it('lets admin create, list and close a rate', function () {
        Sanctum::actingAs($this->admin);

        $created = $this->postJson($this->url, ($this->payload)())
            ->assertCreated()
            ->assertJsonPath('data.outlet_id', $this->outlet->id)
            ->assertJsonPath('data.provider', 'midtrans')
            ->assertJsonPath('data.min_amount', '0.00')
            ->assertJsonPath('data.max_amount', '100000.00')
            ->assertJsonPath('data.percent_rate', '0.0000')
            ->assertJsonPath('data.fixed_fee', '0.00')
            ->assertJsonPath('data.fee_bearer', 'merchant');

        $id = (int) $created->json('data.id');

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->postJson($this->url.'/'.$id.'/close', ['effective_to' => '2026-12-31T00:00:00Z'])
            ->assertOk()
            ->assertJsonPath('data.effective_to', '2026-12-31T00:00:00+00:00');

        $this->postJson($this->url.'/'.$id.'/close', ['effective_to' => '2027-01-01T00:00:00Z'])
            ->assertUnprocessable();

        $this->putJson($this->url.'/'.$id, ['effective_to' => '2027-01-01T00:00:00Z'])
            ->assertUnprocessable();
    });

    it('rejects manager and inactive outlet mutations for admin', function () {
        Sanctum::actingAs($this->manager);
        $rate = PaymentMdrRate::query()->create([
            'outlet_id' => $this->outlet->id,
            'provider' => 'midtrans',
            'payment_method' => 'qris',
            'min_amount' => '0.00',
            'max_amount' => '100000.00',
            'percent_rate' => '0.0000',
            'fixed_fee' => '0.00',
            'fee_bearer' => 'merchant',
            'effective_from' => '2026-12-01 00:00:00+00',
            'created_by_user_id' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->admin);
        $inactive = Outlet::factory()->inactive()->create();

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->postJson($this->url, ($this->payload)())
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->postJson($this->url.'/'.$rate->id.'/close', ['effective_to' => '2026-12-31T00:00:00Z'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');

        // Admin GET audit remains allowed on an inactive outlet.
        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->getJson($this->url)
            ->assertOk();
    });
});

describe('MDR rate validation & half-open intervals', function () {

    it('validates provider, tier bounds and effective period', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ($this->payload)([
            'provider' => 'unknown',
            'min_amount' => '-1.00',
            'max_amount' => '10.00',
            'percent_rate' => '101',
            'fixed_fee' => 'abc',
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'provider', 'min_amount', 'percent_rate', 'fixed_fee',
        ]);

        $this->postJson($this->url, ($this->payload)([
            'min_amount' => '100.00',
            'max_amount' => '50.00',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['max_amount']);

        $this->postJson($this->url, ($this->payload)([
            'effective_from' => '2026-12-10T00:00:00Z',
            'effective_to' => '2026-12-01T00:00:00Z',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
    });

    it('rejects overlapping tiers or periods with mdr_rate_overlap', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ($this->payload)())->assertCreated();

        // Overlapping amount tier in the same provider and period.
        $this->postJson($this->url, ($this->payload)([
            'min_amount' => '100000.01',
            'max_amount' => null,
            'percent_rate' => '0.7000',
        ]))->assertCreated();

        $this->postJson($this->url, ($this->payload)([
            'min_amount' => '50000.00',
            'max_amount' => '50000.01',
            'percent_rate' => '0.7000',
        ]))->assertUnprocessable()->assertJsonPath('code', 'mdr_rate_overlap');

        // Adjacent half-open tier 100000.01..NULL is not ambiguous with 0..100000.00,
        // but the same rate period cannot overlap an existing tier.
        $this->postJson($this->url, ($this->payload)([
            'min_amount' => '200000.00',
            'max_amount' => null,
            'percent_rate' => '1.0000',
        ]))->assertUnprocessable()->assertJsonPath('code', 'mdr_rate_overlap');
    });

    it('closes and opens a rate at the same boundary without overlap', function () {
        Carbon::setTestNow(Carbon::parse('2026-12-01 00:00:00', 'UTC'));
        Sanctum::actingAs($this->admin);

        $first = $this->postJson($this->url, ($this->payload)())->assertCreated();
        $firstId = (int) $first->json('data.id');

        $this->postJson($this->url.'/'.$firstId.'/close', ['effective_to' => '2026-12-15T00:00:00Z'])
            ->assertOk();

        // New tier on the same amount band opening at the exact closing instant T.
        $this->postJson($this->url, ($this->payload)([
            'percent_rate' => '0.7000',
            'effective_from' => '2026-12-15T00:00:00Z',
        ]))->assertCreated();

        // A later new period that tries to overlap the still-open second rate fails.
        $this->postJson($this->url, ($this->payload)([
            'percent_rate' => '0.7000',
            'effective_from' => '2026-12-20T00:00:00Z',
        ]))->assertUnprocessable()->assertJsonPath('code', 'mdr_rate_overlap');

        expect(PaymentMdrRate::query()->count())->toBe(2);
    });

    it('isolates outlet overrides from global rates and other outlets', function () {
        Sanctum::actingAs($this->admin);
        $other = Outlet::factory()->create();

        // Global rate (outlet_id = null).
        $this->postJson($this->url, ($this->payload)(['outlet_id' => null]))->assertCreated();
        // Outlet A override on a different tier.
        $this->postJson($this->url, ($this->payload)([
            'min_amount' => '100000.01',
            'max_amount' => null,
            'percent_rate' => '0.5000',
        ]))->assertCreated();
        // Outlet B override is not visible from Outlet A.
        PaymentMdrRate::query()->create([
            'outlet_id' => $other->id,
            'provider' => 'midtrans',
            'payment_method' => 'qris',
            'min_amount' => '0.00',
            'max_amount' => null,
            'percent_rate' => '1.5000',
            'fixed_fee' => '0.00',
            'fee_bearer' => 'merchant',
            'effective_from' => '2026-12-01 00:00:00+00',
            'created_by_user_id' => $this->admin->id,
        ]);

        $rows = $this->getJson($this->url)->assertOk()->json('data');

        expect(count($rows))->toBe(2)
            ->and(collect($rows)->pluck('outlet_id')->all())->toEqualCanonicalizing([null, $this->outlet->id]);

        // Cannot create a rate for another outlet while scoped to the active one.
        $this->postJson($this->url, ($this->payload)(['outlet_id' => $other->id]))
            ->assertUnprocessable();
    });
});
