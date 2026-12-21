<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/*
 * These tests intentionally do NOT use RefreshDatabase: the fixtures are
 * committed and two separate PHP processes race against them, each with its
 * own database session and short SET LOCAL lock/statement timeouts. Cleanup
 * is explicit so committed rows never leak into other tests.
 */

beforeEach(function () {
    if (! Schema::hasTable('variant_recipes')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function recipeRacePhpCommand(): array
{
    static $command = null;

    if ($command === null) {
        $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("bcmath") ? 0 : 1);']);
        $probe->run();
        $command = $probe->isSuccessful()
            ? [PHP_BINARY]
            : [PHP_BINARY, '-d', 'extension=bcmath'];
    }

    return $command;
}

/**
 * @param  array<string, mixed>  $payload
 */
function recipeRaceStartWorker(array $payload): Process
{
    $connection = (string) config('database.default');
    $config = config("database.connections.{$connection}");

    $payload['env'] = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => $connection,
        'DB_HOST' => (string) $config['host'],
        'DB_PORT' => (string) $config['port'],
        'DB_DATABASE' => (string) $config['database'],
        'DB_USERNAME' => (string) $config['username'],
        'DB_PASSWORD' => (string) $config['password'],
        'DB_URL' => '',
    ];

    $process = new Process(
        [
            ...recipeRacePhpCommand(),
            base_path('tests/Support/recipe_lock_race_worker.php'),
            json_encode($payload, JSON_THROW_ON_ERROR),
        ],
        base_path(),
    );
    $process->setTimeout(20);
    $process->start();

    return $process;
}

/**
 * @return array<string, mixed>
 */
function recipeRaceFinishWorker(Process $process): array
{
    try {
        $process->wait();
    } catch (Throwable $exception) {
        $process->stop(1);

        throw new RuntimeException('Worker timed out: '.$exception->getMessage(), 0, $exception);
    }

    $output = trim($process->getOutput());
    $lines = array_values(array_filter(
        preg_split('/\R/', $output) ?: [],
        static fn (string $line): bool => trim($line) !== ''
    ));
    $lastLine = $lines === [] ? null : $lines[array_key_last($lines)];

    if (! $process->isSuccessful() || ! is_string($lastLine)) {
        throw new RuntimeException(sprintf(
            "Worker failed (exit %s).\nstdout: %s\nstderr: %s",
            var_export($process->getExitCode(), true),
            $output,
            trim($process->getErrorOutput()),
        ));
    }

    $decoded = json_decode($lastLine, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException('Worker returned a non-object result: '.$lastLine);
    }

    /** @var array<string, mixed> $decoded */
    return $decoded;
}

/**
 * A dedicated connection for observing pg_stat_activity. PostgreSQL caches
 * the backend status snapshot for the duration of a transaction, so polling
 * from the connection that holds the parent lock would never see the workers.
 */
function recipeRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

/**
 * Wait until at least $count other sessions are blocked on a lock.
 */
function recipeRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 8.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) recipeRaceProbe()->scalar(
            "select count(*) from pg_stat_activity
             where datname = current_database()
               and wait_event_type = 'Lock'
               and pid <> pg_backend_pid()"
        );

        if ($waiters >= $count) {
            return;
        }

        foreach ($processes as $process) {
            if (! $process->isRunning()) {
                $sessions = recipeRaceProbe()->select(
                    'select pid, state, wait_event_type, wait_event, left(query, 160) as query
                     from pg_stat_activity
                     where datname = current_database() and pid <> pg_backend_pid()'
                );

                throw new RuntimeException(sprintf(
                    'Worker exited before reaching the lock. stdout: %s stderr: %s sessions: %s',
                    trim($process->getOutput()),
                    trim($process->getErrorOutput()),
                    json_encode($sessions),
                ));
            }
        }

        usleep(50_000);
    }

    $sessions = recipeRaceProbe()->select(
        'select pid, state, wait_event_type, wait_event, left(query, 120) as query
         from pg_stat_activity
         where datname = current_database() and pid <> pg_backend_pid()'
    );

    throw new RuntimeException(
        "Timed out waiting for {$count} lock waiter(s). Sessions: ".json_encode($sessions)
    );
}

/**
 * @return array{user: User, unit: Unit, material: RawMaterial, product: Product, variant: ProductVariant}
 */
function recipeRaceFixtures(): array
{
    $user = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
    ]);

    $unit = Unit::factory()->create([
        'code' => 'G-'.strtoupper(bin2hex(random_bytes(2))),
        'dimension' => 'mass',
        'is_active' => true,
    ]);

    $materialCategory = RawMaterialCategory::factory()->create();
    $material = RawMaterial::factory()->create([
        'category_id' => $materialCategory->id,
        'unit' => 'g',
        'base_unit_id' => $unit->id,
        'yield_percent' => '100',
        'is_active' => true,
    ]);

    $productCategory = ProductCategory::factory()->create();
    $product = Product::factory()->create([
        'category_id' => $productCategory->id,
        'stock_mode' => 'recipe',
    ]);
    $variant = ProductVariant::factory()->create([
        'product_id' => $product->id,
        'name' => 'Regular',
    ]);

    return compact('user', 'unit', 'material', 'product', 'variant');
}

/**
 * @param  array{user: User, unit: Unit, material: RawMaterial, product: Product, variant: ProductVariant}  $fixtures
 */
function recipeRaceCleanup(array $fixtures): void
{
    $variantId = $fixtures['variant']->id;
    $materialId = $fixtures['material']->id;

    DB::transaction(function () use ($fixtures, $variantId, $materialId): void {
        // The revision audit trail rejects DELETE via trigger; connect as a
        // replica just for the cleanup of committed test fixtures.
        DB::statement('SET LOCAL session_replication_role = replica');

        DB::table('variant_recipe_revisions')->where('product_variant_id', $variantId)->delete();
        DB::table('variant_recipes')->where('product_variant_id', $variantId)->delete();
        DB::table('outlet_product_variants')->where('product_variant_id', $variantId)->delete();
        DB::table('product_variants')->where('id', $variantId)->delete();
        DB::table('products')->where('id', $fixtures['product']->id)->delete();
        DB::table('product_categories')->where('id', $fixtures['product']->category_id)->delete();
        DB::table('outlet_ingredients')->where('raw_material_id', $materialId)->delete();
        DB::table('raw_materials')->where('id', $materialId)->delete();
        DB::table('raw_material_categories')->where('id', $fixtures['material']->category_id)->delete();
        DB::table('unit_conversions')
            ->where('from_unit_id', $fixtures['unit']->id)
            ->orWhere('to_unit_id', $fixtures['unit']->id)
            ->delete();
        DB::table('units')->where('id', $fixtures['unit']->id)->delete();
        DB::table('users')->where('id', $fixtures['user']->id)->delete();
    });

    DB::purge('pgsql_probe');
}

function recipeRaceActiveRecipesOnInactiveMaterials(): int
{
    return (int) DB::table('variant_recipes')
        ->join('product_variants', 'product_variants.id', '=', 'variant_recipes.product_variant_id')
        ->join('products', 'products.id', '=', 'product_variants.product_id')
        ->join('raw_materials', 'raw_materials.id', '=', 'variant_recipes.raw_material_id')
        ->whereNull('product_variants.deleted_at')
        ->whereNull('products.deleted_at')
        ->where(function ($query): void {
            $query->where('raw_materials.is_active', false)
                ->orWhereNotNull('raw_materials.deleted_at');
        })
        ->count();
}

describe('recipe writes under concurrency', function () {

    it('rejects a save whose material is deactivated while the write is waiting for its variant lock', function () {
        $fixtures = recipeRaceFixtures();
        $recipeProcess = null;

        try {
            $payload = [
                'material_id' => $fixtures['material']->id,
                'unit_id' => $fixtures['unit']->id,
                'variant_id' => $fixtures['variant']->id,
                'user_id' => $fixtures['user']->id,
            ];

            // Hold the variant row so the recipe writer starts its transaction
            // and blocks like a real overlapping save; deactivation does not
            // need the variant lock because there is no recipe line yet.
            DB::beginTransaction();
            DB::table('product_variants')->where('id', $fixtures['variant']->id)->lockForUpdate()->first();

            $recipeProcess = recipeRaceStartWorker([...$payload, 'mode' => 'save_recipe']);

            $deactivateProcess = recipeRaceStartWorker([...$payload, 'mode' => 'deactivate_material']);
            $deactivate = recipeRaceFinishWorker($deactivateProcess);

            expect($deactivate['status'])->toBe(200)
                ->and((bool) DB::table('raw_materials')->where('id', $fixtures['material']->id)->value('is_active'))->toBeFalse();

            DB::rollBack();

            $recipe = recipeRaceFinishWorker($recipeProcess);
            $recipeProcess = null;

            expect($recipe['status'])->toBe(422)
                ->and($recipe['errors'] ?? [])->toHaveKey('items.0.raw_material_id')
                ->and(DB::table('variant_recipes')->where('product_variant_id', $fixtures['variant']->id)->count())->toBe(0)
                ->and((int) DB::table('product_variants')->where('id', $fixtures['variant']->id)->value('recipe_version'))->toBe(0)
                ->and(recipeRaceActiveRecipesOnInactiveMaterials())->toBe(0);
        } finally {
            if ($recipeProcess instanceof Process && $recipeProcess->isRunning()) {
                $recipeProcess->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            recipeRaceCleanup($fixtures);
        }
    });

    it('lets a queued deactivation win the material lock and rejects the waiting recipe save', function () {
        $fixtures = recipeRaceFixtures();
        $recipeProcess = null;
        $deactivateProcess = null;

        try {
            $payload = [
                'material_id' => $fixtures['material']->id,
                'unit_id' => $fixtures['unit']->id,
                'variant_id' => $fixtures['variant']->id,
                'user_id' => $fixtures['user']->id,
            ];

            // Queue deactivation first, then the recipe save, both behind the
            // parent's material lock. Deactivation acquires it first.
            DB::beginTransaction();
            DB::table('raw_materials')->where('id', $fixtures['material']->id)->lockForUpdate()->first();

            $deactivateProcess = recipeRaceStartWorker([...$payload, 'mode' => 'deactivate_material']);
            recipeRaceWaitForLockWaiters(1, $deactivateProcess);

            $recipeProcess = recipeRaceStartWorker([...$payload, 'mode' => 'save_recipe']);
            recipeRaceWaitForLockWaiters(2, $deactivateProcess, $recipeProcess);

            DB::commit();

            $deactivate = recipeRaceFinishWorker($deactivateProcess);
            $deactivateProcess = null;
            $recipe = recipeRaceFinishWorker($recipeProcess);
            $recipeProcess = null;

            expect($deactivate['status'])->toBe(200)
                ->and($recipe['status'])->toBe(422)
                ->and($recipe['errors'] ?? [])->toHaveKey('items.0.raw_material_id')
                ->and((bool) DB::table('raw_materials')->where('id', $fixtures['material']->id)->value('is_active'))->toBeFalse()
                ->and(DB::table('variant_recipes')->where('product_variant_id', $fixtures['variant']->id)->count())->toBe(0)
                ->and((int) DB::table('product_variants')->where('id', $fixtures['variant']->id)->value('recipe_version'))->toBe(0)
                ->and(recipeRaceActiveRecipesOnInactiveMaterials())->toBe(0);
        } finally {
            foreach ([$recipeProcess, $deactivateProcess] as $process) {
                if ($process instanceof Process && $process->isRunning()) {
                    $process->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            recipeRaceCleanup($fixtures);
        }
    });

    it('saves the recipe and makes a concurrent deactivation fail with 409', function () {
        $fixtures = recipeRaceFixtures();
        $recipeProcess = null;
        $deactivateProcess = null;

        try {
            $payload = [
                'material_id' => $fixtures['material']->id,
                'unit_id' => $fixtures['unit']->id,
                'variant_id' => $fixtures['variant']->id,
                'user_id' => $fixtures['user']->id,
            ];

            // Queue the recipe writer first on the material row lock.
            DB::beginTransaction();
            DB::table('raw_materials')->where('id', $fixtures['material']->id)->lockForUpdate()->first();

            $recipeProcess = recipeRaceStartWorker([...$payload, 'mode' => 'save_recipe']);
            recipeRaceWaitForLockWaiters(1, $recipeProcess);

            $deactivateProcess = recipeRaceStartWorker([...$payload, 'mode' => 'deactivate_material']);
            recipeRaceWaitForLockWaiters(2, $recipeProcess, $deactivateProcess);

            DB::commit();

            $recipe = recipeRaceFinishWorker($recipeProcess);
            $recipeProcess = null;
            $deactivate = recipeRaceFinishWorker($deactivateProcess);
            $deactivateProcess = null;

            expect($recipe['status'])->toBe(200)
                ->and($deactivate['status'])->toBe(409)
                ->and($deactivate['affected_variants'] ?? [])->toContainEqual([
                    'product_id' => $fixtures['product']->id,
                    'product_name' => $fixtures['product']->name,
                    'variant_id' => $fixtures['variant']->id,
                    'variant_sku' => $fixtures['variant']->sku,
                    'variant_name' => $fixtures['variant']->name,
                ])
                ->and((bool) DB::table('raw_materials')->where('id', $fixtures['material']->id)->value('is_active'))->toBeTrue()
                ->and(DB::table('variant_recipes')->where('product_variant_id', $fixtures['variant']->id)->count())->toBe(1)
                ->and((int) DB::table('product_variants')->where('id', $fixtures['variant']->id)->value('recipe_version'))->toBe(1)
                ->and(recipeRaceActiveRecipesOnInactiveMaterials())->toBe(0);
        } finally {
            foreach ([$recipeProcess, $deactivateProcess] as $process) {
                if ($process instanceof Process && $process->isRunning()) {
                    $process->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            recipeRaceCleanup($fixtures);
        }
    });
});
