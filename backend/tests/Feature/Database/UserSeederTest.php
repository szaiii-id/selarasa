<?php

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('UserSeeder', function () {

    it('creates one demo account per role in testing', function () {
        $this->seed(UserSeeder::class);

        expect(User::query()->count())->toBe(5)
            ->and(User::query()->pluck('role')->map->value->sort()->values()->all())
            ->toBe(['admin', 'cashier', 'inventory', 'kitchen', 'manager']);
    });

    it('never creates demo credentials outside local/testing', function () {
        $original = app()->environment();

        try {
            app()->detectEnvironment(fn (): string => 'production');
            $before = User::query()->count();

            $this->seed(UserSeeder::class);

            expect(User::query()->count())->toBe($before);
        } finally {
            app()->detectEnvironment(fn (): string => $original);
        }
    });
});
