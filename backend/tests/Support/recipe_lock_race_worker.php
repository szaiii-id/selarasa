<?php

declare(strict_types=1);

use App\Exceptions\RecipeInUseException;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Recipe\VariantRecipeService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Child process for RecipeWriteConcurrencyTest.
 *
 * Boots the application in its own process and runs one recipe write or one
 * raw-material deactivation inside a transaction with short lock/statement
 * timeouts. Prints a single JSON result line so the parent can assert the
 * outcome without sharing a database session.
 */
$payload = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (! is_array($payload)) {
    fwrite(STDERR, "Missing worker payload.\n");
    exit(2);
}

foreach ($payload['env'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$basePath = dirname(__DIR__, 2);

require $basePath.'/vendor/autoload.php';

/** @var Application $app */
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$result = DB::transaction(function () use ($payload): array {
    DB::statement("SET LOCAL lock_timeout = '5s'");
    DB::statement("SET LOCAL statement_timeout = '15s'");

    try {
        if ($payload['mode'] === 'save_recipe') {
            $variant = ProductVariant::query()->findOrFail((int) $payload['variant_id']);
            $user = User::query()->findOrFail((string) $payload['user_id']);

            app(VariantRecipeService::class)->save(
                $variant,
                [[
                    'raw_material_id' => (int) $payload['material_id'],
                    'unit_id' => (int) $payload['unit_id'],
                    'net_qty' => '10',
                ]],
                0,
                null,
                $user,
            );

            return ['status' => 200];
        }

        if ($payload['mode'] === 'deactivate_material') {
            app(InventoryService::class)->updateMaterial((int) $payload['material_id'], [
                'is_active' => false,
            ]);

            return ['status' => 200];
        }

        return ['status' => 400, 'exception' => 'InvalidArgumentException', 'message' => 'Unknown mode.'];
    } catch (ValidationException $exception) {
        return ['status' => 422, 'errors' => $exception->errors()];
    } catch (RecipeInUseException $exception) {
        return ['status' => 409, 'affected_variants' => $exception->affectedVariants()];
    } catch (Throwable $exception) {
        return [
            'status' => 500,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
            'sql_state' => $exception instanceof QueryException ? ($exception->errorInfo[0] ?? null) : null,
        ];
    }
});

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
